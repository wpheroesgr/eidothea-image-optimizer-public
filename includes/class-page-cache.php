<?php
namespace WPHeroes\Eidothea;
\defined('ABSPATH') || exit;

/** Explicit URL plans. No adapter is allowed to turn unknown coverage into a global purge. */
class Page_Cache
{
    const HOOK = 'helios_images_scoped_cache';
    const STATUS = 'helios_images_cache_status';
    const REFERENCES = 'helios_images_page_references';
    private static array $urls = [];
    private static bool $requested = false;

    public static function register(): void
    {
        \add_action(self::HOOK, [self::class,'dispatch'],10,1);
        \add_action('helios_images_optimized',[self::class,'attachment_changed'],10,1);
        \add_action('update_option_'.Settings::OPTION_NAME,[self::class,'settings_changed'],10,2);
        \add_action('admin_post_helios_cache_retry',[self::class,'retry']);
    }


    public static function settings_changed($old,$new): void
    {
        if (!\is_array($old)||!\is_array($new)) return;
        if (($old['delivery_mode']??'picture')===($new['delivery_mode']??'picture') && ($old['inline_backgrounds']??0)===($new['inline_backgrounds']??0)) return;
        foreach ((array)\get_option(self::REFERENCES,[]) as $page=>$ids) self::collect($page);
    }

    /** Strictly same-origin, query-free URLs; no private backup or staging URLs. */
    public static function public_url(string $url): bool
    {
        $p=\wp_parse_url($url); $h=\wp_parse_url(\home_url('/'));
        if (!$p || !$h || !\in_array($p['scheme']??'', ['http','https'],true) || ($p['scheme']??'')!==($h['scheme']??'') || \strtolower($p['host']??'')!==\strtolower($h['host']??'') || ($p['port']??null)!==($h['port']??null)) return false;
        if (isset($p['user'])||isset($p['pass'])||isset($p['query'])||isset($p['fragment'])) return false;
        $path=\rawurldecode($p['path']??'/');
        return !\preg_match('~(?:%|\.\.|[\\\\\x00-\x20]|helios-(?:original|prior|stage|replacement|tmp)|\.helios\.(?:json|lock|bak))~i',$path);
    }

    public static function collect(string $url): void
    {
        if (!\function_exists('home_url') || !self::public_url($url)) return;
        self::$urls[$url]=true;
        self::request_purge();
        // Flush bounded chunks, retaining every URL instead of truncating large libraries.
        if (\count(self::$urls)>=100) self::purge();
    }

    public static function file_changed(string $path): void
    {
        if (!\function_exists('wp_get_upload_dir')) return;
        $u=\wp_get_upload_dir(); $base=\rtrim($u['basedir'],'/').'/';
        if (0!==\strpos($path,$base)) return;
        $relative=\substr($path,\strlen($base));
        self::collect(\rtrim($u['baseurl'],'/').'/'.\implode('/',\array_map('rawurlencode',\explode('/',$relative))));
    }

    public static function attachment_changed(int $id): void
    {
        if (!\function_exists('home_url')) return;
        $file=(string)\get_attached_file($id); if (''===$file) return;
        $meta=(array)\wp_get_attachment_metadata($id);
        $files=[$file];
        foreach (($meta['sizes']??[]) as $size) if (!empty($size['file']) && \basename($size['file'])===$size['file']) $files[]=\dirname($file).'/'.$size['file'];
        if (!empty($meta['original_image']) && \basename($meta['original_image'])===$meta['original_image']) $files[]=\dirname($file).'/'.$meta['original_image'];
        foreach (\array_unique($files) as $path) foreach (['','.helios.webp','.helios.avif'] as $suffix) self::file_changed($path.$suffix);
        self::selected_files_changed($id, []);
    }

    /** Invalidate the explicitly changed public files and known pages for this attachment. */
    public static function selected_files_changed(int $id,array $files,array $pages=[]): void
    {
        foreach ($files as $path) self::file_changed($path);
        foreach ($pages as $page) self::collect($page);
        $refs=(array)\get_option(self::REFERENCES,[]);
        foreach ($refs as $page=>$ids) if (\in_array($id,(array)$ids,true)) self::collect($page);
        $parent=(int)\wp_get_post_parent_id($id);
        if ($parent>0 && 'publish'===\get_post_status($parent) && !\post_password_required($parent)) self::collect((string)\get_permalink($parent));
        foreach ((array)\apply_filters('helios_images_affected_page_urls',[],$id) as $page) if (\is_string($page)) self::collect($page);
    }

    public static function remember(string $page,array $ids): void
    {
        if (!self::public_url($page)) return;
        $refs=(array)\get_option(self::REFERENCES,[]);
        unset($refs[$page]); $refs[$page]=\array_values(\array_unique(\array_filter(\array_map('intval',$ids))));
        $refs=\array_slice($refs,-50,null,true);
        \update_option(self::REFERENCES,$refs,false);
    }

    /** Legacy no-argument callers only flush an already collected plan. */
    public static function request_purge(): void
    {
        if (self::$requested || !\function_exists('add_action')) return;
        self::$requested=true; \add_action('shutdown',[self::class,'purge'],5);
    }

    public static function purge(): void
    {
        self::$requested=false;
        if ([]===self::$urls) return;
        $urls=\array_keys(self::$urls); self::$urls=[];
        $job=['urls'=>$urls,'time'=>\time(),'attempt'=>0,'state'=>'queued','adapters'=>[], 'coverage'=>'Known references only; unknown pages and browser caches require review.'];
        // Persist in cron arguments: WP-Cron owns the durable queue, not a transient.
        $scheduled=\wp_schedule_single_event(\time()+2,self::HOOK,[$job],true);
        if (\is_wp_error($scheduled) || false===$scheduled) {
            $job['state']='failed'; $job['error']='Could not schedule cache invalidation; retry from Eidothea.';
        }
        \update_option(self::STATUS,$job,false);
    }

    public static function dispatch(array $job): void
    {
        $urls=\array_values(\array_unique(\array_filter((array)($job['urls']??[]),[self::class,'public_url'])));
        if ([]===$urls || \count($urls)>100) return;
        $job['urls']=$urls; $job['attempt']=(int)($job['attempt']??0)+1; $job['adapters']=[]; $failed=false;
        foreach (\array_chunk($urls,30) as $chunk) {
            try {
                if (\has_action('swcfpc_purge_cache')) {
                    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Standard WordPress cache-plugin bypass constant.
                    if (!\defined('DONOTCACHEPAGE')) \define('DONOTCACHEPAGE',true);
                    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Public Super Page Cache URL API.
                    \do_action('swcfpc_purge_cache',$chunk);
                    $job['adapters']['Super Page Cache']='dispatched_unconfirmed';
                }
                if (\function_exists('wpsc_delete_url_cache')) {
                    $ok=true; foreach ($chunk as $url) $ok=\wpsc_delete_url_cache($url)&&$ok;
                    $job['adapters']['WP Super Cache']=$ok?'accepted':'unsupported_urls';
                }
                if (\function_exists('w3tc_flush_url')) {
                    $ok=true; foreach ($chunk as $url) $ok=(false!==\w3tc_flush_url($url))&&$ok;
                    $job['adapters']['W3 Total Cache']=$ok?'accepted':'failed'; $failed=$failed||!$ok;
                }
                if (\has_action('litespeed_purge_url')) {
                    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Public LiteSpeed URL API.
                    foreach ($chunk as $url) \do_action('litespeed_purge_url',$url);
                    $job['adapters']['LiteSpeed Cache']='dispatched_unconfirmed';
                }
                // Hosts may explicitly register a URL-only adapter; legacy broad hook is not invoked.
                if (\has_action('helios_images_purge_urls')) {
                    \do_action('helios_images_purge_urls',$chunk);
                    $job['adapters']['Owner-configured URL adapter']='dispatched_unconfirmed';
                }
            } catch (\Throwable $e) { $failed=true; $job['error']='Adapter interrupted; retry required.'; }
        }
        $job['state']=$failed?'failed':([]===$job['adapters']?'unsupported':'dispatched');
        if ($failed && $job['attempt']<3) {
            \wp_schedule_single_event(\time()+60*$job['attempt'],self::HOOK,[$job]);
            $job['state']='retry_queued';
        }
        $job['time']=\time(); \update_option(self::STATUS,$job,false);
        \do_action('helios_images_cache_result',$job);
    }

    public static function retry(): void
    {
        if (!\current_user_can('manage_options')) \wp_die('Forbidden','',['response'=>403]);
        \check_admin_referer('helios_cache_retry');
        $job=\get_option(self::STATUS,[]);
        if (!empty($job['urls']) && !\in_array($job['state']??'', ['queued','retry_queued'],true)) {
            $job['attempt']=0; self::dispatch($job);
        }
        \wp_safe_redirect(\admin_url('admin.php?page='.Settings::PAGE_SLUG.'#helios-settings')); exit;
    }

    public static function render(): void
    {
        if (!\current_user_can('manage_options')) return;
        $job=\get_option(self::STATUS,[]);
        ?>
        <details class="helios-note helios-help helios-delivery-diagnostics">
            <summary><?php \esc_html_e('Refresh affected caches', 'eidothea-image-optimizer'); ?></summary>
            <p><?php \esc_html_e('Eidothea requests a refresh for changed image URLs and known affected pages. It does not clear the whole site.', 'eidothea-image-optimizer'); ?></p>
            <ol class="helios-steps">
                <li><?php \esc_html_e('Check the pages where the changed images appear.', 'eidothea-image-optimizer'); ?></li>
                <li><?php \esc_html_e('If old images remain, review the cache status and retry the listed URLs.', 'eidothea-image-optimizer'); ?></li>
                <li><?php \esc_html_e('Run the page check again to confirm fresh images are served.', 'eidothea-image-optimizer'); ?></li>
            </ol>
            <details class="helios-help"><summary><?php \esc_html_e('Cache coverage and limitations', 'eidothea-image-optimizer'); ?></summary>
                <p><?php \esc_html_e('Unknown pages, external caches and browser caches may need a manual refresh. Delivery setting changes also require checking cached HTML. An accepted refresh request does not prove fresh content. CDN credentials and cache lifetimes are not changed.', 'eidothea-image-optimizer'); ?></p>
            </details>
            <?php if ($job) :
                $states=['queued'=>__('Queued','eidothea-image-optimizer'),'retry_queued'=>__('Retry queued','eidothea-image-optimizer'),'failed'=>__('Failed; review or retry','eidothea-image-optimizer'),'unsupported'=>__('No supported adapter','eidothea-image-optimizer'),'dispatched'=>__('Sent to cache adapters; verification required','eidothea-image-optimizer')]; ?>
                <?php /* translators: 1: URL count, 2: adapter dispatch state, 3: attempt number. */ ?>
                <p><?php echo \esc_html(\sprintf(__('Latest plan: %1$d URLs · %2$s · attempt %3$d.','eidothea-image-optimizer'),\count($job['urls']),$states[$job['state']]??$job['state'],$job['attempt'])); ?></p>
                <details class="helios-help"><summary><?php \esc_html_e('Cache request evidence','eidothea-image-optimizer'); ?></summary><pre><?php echo \esc_html(\wp_json_encode($job,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)); ?></pre></details>
                <?php if (!\in_array($job['state'],['queued','retry_queued'],true)) : ?>
                    <a class="button" href="<?php echo \esc_url(\wp_nonce_url(\admin_url('admin-post.php?action=helios_cache_retry'),'helios_cache_retry')); ?>"><?php \esc_html_e('Retry these URLs','eidothea-image-optimizer'); ?></a>
                <?php endif; ?>
            <?php endif; ?>
        </details>
        <?php
    }
}
