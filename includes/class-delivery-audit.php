<?php
namespace WPHeroes\Eidothea;
\defined('ABSPATH') || exit;

/** Administrator-selected browser samples, separate from anonymous HTTP probes and traffic analytics. */
class Delivery_Audit
{
    const KEY='helios_page_audit_';
    const MAX_PAGES=3;
    const MAX_IMAGES=12;
    const MAX_BYTES=2097152;

    public function register(): void
    {
        \add_action('wp_ajax_eidothea_cache_page', [$this, 'cache_page']);
        \add_action('wp_ajax_helios_audit_start',[$this,'start']);
        \add_action('wp_ajax_helios_audit_record',[$this,'record']);
        \add_action('wp_ajax_helios_baseline_remove',[$this,'remove_baseline']);
        \add_action('wp_ajax_helios_audit_size', [$this, 'create_size']);
        \add_action('admin_enqueue_scripts',[$this,'assets']);
    }
    public function assets(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin screen selection, no mutation.
        if (!\current_user_can('manage_options') || \sanitize_key(\wp_unslash($_GET['page']??''))!==Settings::PAGE_SLUG) return;
        \wp_enqueue_script('helios-audit',PLUGIN_URL.'assets/js/delivery-audit.js',[],PLUGIN_VERSION,true);
        \wp_enqueue_script('eidothea-cache', PLUGIN_URL.'assets/js/cache-intelligence.js', ['helios-audit'], PLUGIN_VERSION, true);
        \wp_localize_script('eidothea-cache', 'EidotheaCache', [
            'bad' => __('Use a published page on this site without a query. Cart, checkout and account pages are excluded.', 'eidothea-image-optimizer'),
            'error' => __('Could not compare both HTML responses. Check for redirects, blocked requests or pages over 2 MB.', 'eidothea-image-optimizer'),
            'comingSoon' => __('Visitors see the WooCommerce coming soon page. Image delivery cannot be compared until the store is visible.', 'eidothea-image-optimizer'),
            'guest' => __('Visitor without cookies', 'eidothea-image-optimizer'),
            'admin' => __('Signed in', 'eidothea-image-optimizer'),
            'unknown' => __('No cache status reported', 'eidothea-image-optimizer'),
            'age' => __('Age in seconds', 'eidothea-image-optimizer'),
            'count' => __('Local image files', 'eidothea-image-optimizer'),
            'same' => __('The local image references match. This does not confirm the format actually served.', 'eidothea-image-optimizer'),
            'empty' => __('No comparable local image references found.', 'eidothea-image-optimizer'),
            'different' => __('Image references differ. Personalized content can also cause this. Purge this page in your cache tool, then recheck here.', 'eidothea-image-optimizer'),
            'stale' => __('Possible stale visitor HTML. The cache reports a hit and the visitor page lacks modern copies found in the signed-in page.', 'eidothea-image-optimizer'),
            'guestOnly' => __('Only for visitors', 'eidothea-image-optimizer'),
            'adminOnly' => __('Only when signed in', 'eidothea-image-optimizer'),
            'resolved' => __('The previous differences have cleared.', 'eidothea-image-optimizer'),
            'persists' => __('The same differences remain. Check the hosting cache, CDN and theme rules.', 'eidothea-image-optimizer'),
            'limit' => __('Comparison limit reached. Try a smaller page.', 'eidothea-image-optimizer'),
            'list' => __('Showing up to 10 filenames per group.', 'eidothea-image-optimizer'),
            'working' => __('Comparing page responses…', 'eidothea-image-optimizer'),
        ]);
        \wp_localize_script('helios-audit', 'HeliosAudit', [
            'url'=>\admin_url('admin-ajax.php'), 'nonce'=>\wp_create_nonce('helios_audit'),
            'frameTitle'=>__('Eidothea delivery sample','eidothea-image-optimizer'), 'working'=>__('Checking selected pages…','eidothea-image-optimizer'),
            'failed'=>__('Check stopped. Review the error and try again.','eidothea-image-optimizer'),
            'unavailable'=>__('Saved page is no longer available for sampling:', 'eidothea-image-optimizer'),
            'saved'=>__('Delivery baseline saved.', 'eidothea-image-optimizer'),
            'removed'=>__('Delivery baseline removed.', 'eidothea-image-optimizer'),
            'devicesMobile' => __('Mobile (390 px)', 'eidothea-image-optimizer'),
            'devicesDesktop' => __('Desktop (1366 px)', 'eidothea-image-optimizer'),
            'prev' => __('Before the trial', 'eidothea-image-optimizer'),
            'next' => __('After the trial', 'eidothea-image-optimizer'),
            'absent' => __('The selected image was not found on this page.', 'eidothea-image-optimizer'),
            'unknown' => __('Could not measure this page.', 'eidothea-image-optimizer'),
            'cache' => __('Cached or transfer size unavailable', 'eidothea-image-optimizer'),
            'original' => __('Original format served', 'eidothea-image-optimizer'),
            'mime' => __('Format unavailable', 'eidothea-image-optimizer'),
            'changed' => __('The selected size or display settings changed. Compare the URLs below.', 'eidothea-image-optimizer'),
            'savedBytes' => __('Fewer bytes transferred', 'eidothea-image-optimizer'),
            'extraBytes' => __('Additional bytes transferred', 'eidothea-image-optimizer'),
            'same' => __('Transfer size unchanged', 'eidothea-image-optimizer'),
            'retry' => __('Measure this page again', 'eidothea-image-optimizer'),
            'storage' => __('Allow session storage or clear the page URL to run the image trial alone.', 'eidothea-image-optimizer'),
            'multiple' => __('Multiple requests for this image. Transfer size unavailable.', 'eidothea-image-optimizer'),
            'finished'=>__('Page check finished.', 'eidothea-image-optimizer'),
        ]);
    }


    /** Validate the page only. Both HTML responses stay in the administrator's tab. */
    public function cache_page(): void
    {
        if (!\current_user_can('manage_options')) \wp_send_json_error([], 403);
        \check_ajax_referer('helios_audit', 'nonce');
        $url = isset($_POST['page']) && \is_string($_POST['page']) ? \esc_url_raw(\wp_unslash($_POST['page']), ['http', 'https']) : '';
        $page = \strlen($url) <= 2048 ? self::page($url) : '';
        if (!$page || !Page_Cache::public_url($page)) \wp_send_json_error([], 400);
        if (\function_exists('wc_get_page_id')) {
            $id = (int) \url_to_postid($page);
            foreach (['cart', 'checkout', 'myaccount'] as $name) {
                $private = (int) \wc_get_page_id($name);
                if ($private > 0 && ($private === $id || \untrailingslashit((string) \get_permalink($private)) === \untrailingslashit($page))) {
                    \wp_send_json_error([], 400);
                }
            }
        }
        \wp_send_json_success(['page' => $page, 'uploads' => \wp_get_upload_dir()['baseurl']]);
    }

    public function create_size(): void
    {
        if (!\current_user_can('manage_options')) \wp_send_json_error(['message'=>'Forbidden'],403);
        \check_ajax_referer('helios_audit', 'nonce');
        $id = \absint(\wp_unslash($_POST['attachment'] ?? 0));
        $width = \absint(\wp_unslash($_POST['width'] ?? 0));
        if (!$id || !\in_array($width, Responsive_Cleanup::WIDTHS, true) || !\current_user_can('edit_post', $id)) {
            \wp_send_json_error(['message' => __('This image or size is not available.', 'eidothea-image-optimizer')], 400);
        }
        if (!(new Converter())->create_responsive_size($id, $width)) {
            \wp_send_json_error(['message' => __('Could not add this size. Check for an existing size, a pending image action or a server limit.', 'eidothea-image-optimizer')], 409);
        }
        \wp_send_json_success(['message' => __('Responsive size ready. Run the page check again to see what the browser selects.', 'eidothea-image-optimizer')]);
    }

    private static function preview(int $id, int $need): string
    {
        if (!$id || !\current_user_can('edit_post', $id)) return '';
        $metadata = \wp_get_attachment_metadata($id);
        if (!\is_array($metadata) || empty($metadata['width'])) return '';
        foreach (Responsive_Cleanup::WIDTHS as $width) {
            if ($width < $need || $width >= ((int) $metadata['width']) * 0.8 ||
                \get_post_meta($id, Responsive_Cleanup::key($width), true)) continue;
            if (\in_array($width, \array_map('intval', \array_column((array) ($metadata['sizes'] ?? []), 'width')), true)) return '';
            /* translators: %d: optional new responsive size width in pixels. */
            $label = \sprintf(__('Add %d px size to this image', 'eidothea-image-optimizer'), $width);
            return '<p><button class="button" type="button" data-helios-size="' . (int) $width . '" data-helios-attachment="' . (int) $id . '">' . \esc_html($label) . '</button> <span role="status"></span></p>';
        }
        return '';
    }

    /** Canonical public pages only. No arbitrary endpoint, credentials, query, draft or password page. */
    public static function page(string $url): string
    {
        if (!Page_Cache::public_url($url)) return '';
        $home=\home_url('/');
        if (\untrailingslashit($url)===\untrailingslashit($home)) return $home;
        if (\post_type_exists('product') && \is_post_type_viewable('product') && ($archive = \get_post_type_archive_link('product')) &&
            \untrailingslashit($url) === \untrailingslashit($archive)) {
            $shop_id = \function_exists('wc_get_page_id') ? \wc_get_page_id('shop') : 0;
            $shop = $shop_id > 0 ? \get_post($shop_id) : null;
            return !$shop || ('publish' === $shop->post_status && !$shop->post_password) ? $archive : '';
        }
        $id=(int)\url_to_postid($url); $post=$id?\get_post($id):null;
        if (!$post || 'publish'!==$post->post_status || !empty($post->post_password) || !\is_post_type_viewable($post->post_type)) return '';
        $canonical=(string)\get_permalink($id);
        return \untrailingslashit($url)===\untrailingslashit($canonical)?$canonical:'';
    }
    public function start(): void
    {
        if (!\current_user_can('manage_options')) \wp_send_json_error(['message'=>'Forbidden'],403);
        \check_ajax_referer('helios_audit','nonce');
        $mode = \sanitize_key(\wp_unslash($_POST['mode'] ?? ''));
        $baseline = 'recheck' === $mode ? Delivery_Baseline::get() : [];
        if ('recheck' === $mode && !$baseline) {
            \wp_send_json_error(['message'=>__('Save a delivery baseline before running a recheck.', 'eidothea-image-optimizer')], 409);
        }
        $input = $baseline ? \implode("\n", \array_keys($baseline['pages'])) : \sanitize_textarea_field(\wp_unslash($_POST['pages']??''));
        if (!\is_string($input)||\strlen($input)>6000) \wp_send_json_error(['message'=>__('Enter up to three published page URLs.','eidothea-image-optimizer')],400);
        $lines=\array_values(\array_unique(\array_filter(\array_map('trim',\preg_split('/\R/',$input)))));
        if (!$lines||\count($lines)>self::MAX_PAGES) \wp_send_json_error(['message'=>__('Enter one to three published page URLs.','eidothea-image-optimizer')],400);
        $pages = [];
        $unavailable = [];
        foreach ($lines as $line) {
            $page = self::page($line);
            if ($page) {
                $pages[] = $page;
            } elseif ($baseline) {
                $unavailable[] = $line;
            } else {
                \wp_send_json_error(['message'=>__('Use canonical published page URLs on this site, without queries or passwords.','eidothea-image-optimizer')],400);
            }
        }
        $pages = \array_values(\array_unique($pages));
        $run=['token'=>\wp_generate_password(24,false),'pages'=>$pages,'done'=>[],'started'=>\time(),
            'mode'=>\in_array($mode, ['save','recheck'], true) ? $mode : 'audit',
            'client'=>\hash('sha256', \substr(\sanitize_text_field(\wp_unslash($_SERVER['HTTP_USER_AGENT'] ?? '')),0,512)),
            'captured'=>[], 'baseline'=>$baseline];
        \set_transient(self::KEY.'run_'.\get_current_user_id(),$run,300);
        \wp_send_json_success(['token'=>$run['token'], 'pages'=>$pages, 'unavailable'=>$unavailable]);
    }

    public function remove_baseline(): void
    {
        if (!\current_user_can('manage_options')) \wp_send_json_error(['message'=>'Forbidden'],403);
        \check_ajax_referer('helios_audit','nonce');
        \delete_transient(self::KEY.'run_'.\get_current_user_id());
        Delivery_Baseline::remove();
        \wp_send_json_success(['baseline'=>Delivery_Baseline::summary([])]);
    }

    /** Reject private networks even when WordPress would exempt its own host. */
    public static function public_host(string $host): bool
    {
        if (\filter_var($host,FILTER_VALIDATE_IP)) return false!==\filter_var($host,FILTER_VALIDATE_IP,FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE);
        if (!\preg_match('/^[a-z0-9.-]+$/iD',$host)||false===\strpos($host,'.')) return false;
        $ips=@\gethostbynamel($host)?:[];
        if (\function_exists('dns_get_record')) foreach ((array)@\dns_get_record($host,DNS_AAAA) as $record) if (isset($record['ipv6'])) $ips[]=$record['ipv6'];
        if (!$ips) return false;
        foreach ($ips as $ip) if (!\filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)) return false;
        return true;
    }

    public static function asset(string $url): string
    {
        if (\strlen($url) > 2048 || !Page_Cache::public_url($url)) return '';
        $url = \esc_url_raw($url, ['http', 'https']);
        if ('' === $url || !Page_Cache::public_url($url)) return '';
        $u=\wp_get_upload_dir(); $base=\rtrim($u['baseurl'],'/').'/';
        if (0!==\strpos($url,$base) || !\preg_match('/\.(?:png|jpe?g|gif|webp|avif)$/iD',$url)) return '';
        $path=$u['basedir'].'/'.\rawurldecode(\substr($url,\strlen($base)));
        $root=\realpath($u['basedir']); $real=\realpath($path);
        // Missing sidecars can still be probed (404/stale-cache evidence), but a symlink cannot escape uploads.
        if ($real && (!$root || 0!==\strpos($real,$root.DIRECTORY_SEPARATOR))) return '';
        return $url;
    }

    public function probe(string $url): array
    {
        $r=\wp_safe_remote_get($url,['timeout'=>2,'redirection'=>0,'reject_unsafe_urls'=>true,'limit_response_size'=>self::MAX_BYTES,'headers'=>['Accept'=>'image/avif,image/webp,image/*;q=0.8']]);
        if (\is_wp_error($r)) return ['state'=>'unavailable','reason'=>__('Public HTTP probe failed or was blocked.','eidothea-image-optimizer')];
        $body=\wp_remote_retrieve_body($r); $length=\strlen($body); $complete=$length<self::MAX_BYTES;
        $format=Delivery_Diagnostics::format($body); $mime=\strtolower((string)\wp_remote_retrieve_header($r,'content-type'));
        $dimensions=@\getimagesizefromstring($body);
        $status=(int)\wp_remote_retrieve_response_code($r);
        $probe = ['state'=>$complete&&$status===200&&$format!=='unknown'&&0===\strpos($mime,'image/'.$format)?'sample_verified':'unverified','status'=>$status,'format'=>$format,'mime'=>$mime,'body_bytes'=>$length,'complete'=>$complete,'dimensions'=>$dimensions?[(int)$dimensions[0],(int)$dimensions[1]]:null,'sha256'=>$complete?\hash('sha256',$body):null,'cache'=>(string)\wp_remote_retrieve_header($r,'cf-cache-status'),'age'=>(string)\wp_remote_retrieve_header($r,'age')];
        if ($complete && $status === 200 && self::asset($url)) {
            $uploads = \wp_get_upload_dir();
            $base = \rtrim($uploads['baseurl'], '/') . '/';
            $path = $uploads['basedir'] . '/' . \rawurldecode(\substr($url, \strlen($base)));
            $expected = \is_file($path) && \wp_filesize($path) <= self::MAX_BYTES ? \hash_file('sha256', $path) : false;
            $probe['matches_current_disk'] = \is_string($expected) ? \hash_equals($expected, $probe['sha256']) : null;
            $probe['freshness'] = $probe['matches_current_disk'] === null ? 'unknown' :
                ($probe['matches_current_disk'] ? 'verified_current_bytes' : 'stale_or_negotiated_bytes');
        }
        return $probe;
    }

    public function record(): void
    {
        if (!\current_user_can('manage_options')) \wp_send_json_error(['message'=>'Forbidden'],403);
        \check_ajax_referer('helios_audit','nonce');
        $run=\get_transient(self::KEY.'run_'.\get_current_user_id());
        $token=\is_string($_POST['token']??null)?\sanitize_text_field(\wp_unslash($_POST['token'])):'';
        $page=\is_string($_POST['page']??null)?self::page(\esc_url_raw(\wp_unslash($_POST['page']))):'';
        if (!\is_array($run)||!isset($run['mode'])||!\hash_equals($run['token'],$token)||''===$page||!\in_array($page,$run['pages'],true)||isset($run['done'][$page])||\time()-$run['started']>300) \wp_send_json_error(['message'=>__('Expired or invalid page sample.','eidothea-image-optimizer')],400);
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Bounded JSON decoded below; each field is allowlisted before network or escaped output.
        $raw=\wp_unslash($_POST['observations']??'');
        if (!\is_string($raw)||\strlen($raw)>49152) \wp_send_json_error(['message'=>__('Sample too large.','eidothea-image-optimizer')],400);
        $input=\json_decode($raw,true,12);
        if (!\is_array($input)||\count($input)>2) \wp_send_json_error(['message'=>__('At most 12 image observations per page.','eidothea-image-optimizer')],400);
        // Consume before network work. Replays cannot trigger further probes.
        $run['done'][$page]=true; \set_transient(self::KEY.'run_'.\get_current_user_id(),$run,300);
        $started=\microtime(true); $deadline=$started+12; $probes=[]; $rows=[]; $ids=[];
        $host=(string)\wp_parse_url(\home_url('/'),PHP_URL_HOST);
        $public=self::public_host($host);
        $delivery=new Delivery();
        $viewports = [];
        foreach ($input as $sample) {
            if (!\is_array($sample) || !\is_array($sample['rows'] ?? null)) continue;
            $width = (int) self::number($sample['width'] ?? null, 1366);
            if (!\in_array($width, [390, 1366], true) || isset($viewports[$width])) continue;
            $dpr = \max(1.0, self::number($sample['dpr'] ?? null, 8));
            $target = \max($dpr, $width === 390 ? 2 : 1);
            $lcp = \is_array($sample['lcp'] ?? null) ? $sample['lcp'] : [];
            $kind = $lcp['kind'] ?? '';
            $coverage = $sample['coverage'] ?? '';
            $viewports[$width] = ['width' => $width, 'height' => (int) self::number($sample['height'] ?? null, 1500),
                'coverage' => \in_array($coverage, ['observed', 'partial', 'unavailable'], true) ? $coverage : 'unavailable',
                'dpr' => $dpr, 'target_dpr' => $target,
                'lcp' => \in_array($kind, ['image', 'text'], true) ? $kind : 'unknown', 'time' => self::number($lcp['time'] ?? null, 10000)];
            $filenames = \array_slice((array) ($sample['responsiveFiles'] ?? []), 0, 80);
            $viewports[$width]['responsive_files'] = \array_values(\array_filter($filenames, static function ($file): bool {
                return \is_string($file) && \strlen($file) <= 255 && \sanitize_file_name($file) === $file &&
                    1 === \preg_match('/-helios-responsive-(?:480|768|960|1280|1600)\.(?:jpe?g|png|webp)$/iD', $file);
            }));
            $viewports[$width]['reference_scan_complete'] = true === ($sample['referenceScanComplete'] ?? false) &&
                \count($filenames) === \count($viewports[$width]['responsive_files']);
            foreach (\array_slice($sample['rows'], 0, 6) as $observation) {
                if (!\is_array($observation)) continue;
                $url=\is_string($observation['selected']??null)?$observation['selected']:'';
                $safe=self::asset($url);
                $original=\preg_replace('/\.helios\.(?:avif|webp)$/i','',$safe);
                $disk=[];
                if ($original) foreach (['webp','avif'] as $f) { $variant=$delivery->disk_variant_url($original,$f); if (''!==$variant) $disk[$f]=$variant; }
                $candidates=[];
                foreach (\array_slice((array) ($observation['candidates'] ?? []), 0, 8) as $candidate) {
                    $candidate = \is_string($candidate) ? self::asset($candidate) : '';
                    if ('' !== $candidate) $candidates[] = $candidate;
                }
                if ($safe && !isset($probes[$safe])) $probes[$safe]=!$public?['state'=>'unavailable','reason'=>__('Private/local destination; public probe blocked.','eidothea-image-optimizer')]:(\microtime(true)>$deadline-2?['state'=>'untested','reason'=>__('Page probe time budget reached.','eidothea-image-optimizer')]:$this->probe($safe));
                $http=$safe?$probes[$safe]:['state'=>'untested','reason'=>__('Outside same-site public uploads scope.','eidothea-image-optimizer')];
                $modern=(bool)\preg_match('/\.helios\.(?:avif|webp)$/i',$url);
                $reason=!$safe?__('Selection unknown or outside same-site uploads scope; untested.','eidothea-image-optimizer'):($modern?__('Browser selected a modern URL.','eidothea-image-optimizer'):(!$url?__('No unambiguous browser selection observed.','eidothea-image-optimizer'):($disk?__('Original selected; modern copy exists. Check candidates, browser support and delivery policy.','eidothea-image-optimizer'):__('Original selected; no eligible on-disk modern copy found for this URL.','eidothea-image-optimizer'))));
                $row=['kind'=>($observation['kind']??'')==='background'?'inline_background':'img','browser_url'=>\substr($safe,0,2048),'candidates'=>$candidates,'disk'=>$disk,'browser_requested'=>(true === ($observation['requested'] ?? false)),'browser_encoded_bytes'=>isset($observation['encodedBytes'])&&\is_numeric($observation['encodedBytes'])&&$observation['encodedBytes']>0?\min(1073741824,(int)$observation['encodedBytes']):null,'intrinsic'=>self::pair($observation['intrinsic']??[]),'rendered'=>self::pair($observation['rendered']??[]),'fallback'=>$safe?!$modern:null,'reason'=>$reason,'http'=>$http];
                if ('audit' !== $run['mode']) $row += self::baseline_evidence($observation, $safe, $original);
                $id = $original ? self::attachment($original) : 0;
                if ($id) $ids[] = $id;
                $row['attachment'] = $id;
                $row['viewport'] = $width;
                $row['loaded'] = true === ($observation['loaded'] ?? false);
                $row['sizing'] = !$row['browser_requested'] || ('img' === $row['kind'] && !$row['loaded'])
                    ? [] : self::sizing($observation, self::dimensions($safe), $target, $row['browser_encoded_bytes']);
                if ($viewports[$width]['lcp'] === 'image' && (true === ($observation['lcp'] ?? false))) {
                    $row['lcp'] = [
                        'measured' => isset($observation['download']) && \is_numeric($observation['download']),
                        'lazy' => (true === ($observation['lazy'] ?? false)),
                        'high' => ($observation['priority'] ?? '') === 'high',
                        'preload' => \in_array($observation['preload'] ?? '', ['conflict', 'duplicate'], true) ? $observation['preload'] : '',
                        'discovery' => self::number($observation['discovery'] ?? null, 10000),
                        'download' => self::number($observation['download'] ?? null, 10000),
                        'render_delay' => self::number($observation['renderDelay'] ?? null, 10000),
                    ];
                }
                $rows[] = $row;
            }
        }
        $report=['page'=>$page,'time'=>\time(),'scope'=>__('Administrator signed-in browser; anonymous HTTP probes are separate samples. Up to six images per viewport, first 1000 elements, one page at a time. External CSS, arbitrary dynamic states and unloaded images are untested. Zero/unavailable Resource Timing bytes are unknown, not zero-byte downloads.','eidothea-image-optimizer'),'elapsed_seconds'=>\round(\microtime(true)-$started,2),'rows'=>$rows,'viewports'=>$viewports];
        if ('audit' !== $run['mode']) {
            $this->record_baseline($run, $report);
        }
        Page_Cache::remember($page,$ids);
        $reports=\get_transient(self::KEY.\get_current_user_id()); $reports=\is_array($reports)?$reports:[];
        $reports[$page]=$report; $reports=\array_slice($reports,-3,null,true);
        \set_transient(self::KEY.\get_current_user_id(),$reports,HOUR_IN_SECONDS);
        Responsive_Cleanup::record_page($page, $report['time'], $viewports);
        \do_action('helios_images_delivery_sample', $report);
        \wp_send_json_success(['html'=>self::html($report)]);
    }

    private static function baseline_evidence(array $observation, string $url, string $original): array
    {
        $asset = $observation['image'] ?? '';
        $asset = \is_string($asset) && \strlen($asset) <= 2048 ? self::asset($asset) : '';
        $slot = $observation['slot'] ?? '';
        $slot = \is_string($slot) && \preg_match('/^[a-zA-Z0-9_:.\-]{1,100}$/D', $slot) ? $slot : '';
        $type = $observation['contentType'] ?? '';
        $mime = (true === ($observation['requested'] ?? false)) && \is_string($type) ? $type : '';
        $format = ['image/avif'=>'avif', 'image/webp'=>'webp', 'image/jpeg'=>'jpeg', 'image/png'=>'png', 'image/gif'=>'gif'][$mime] ?? '';
        $source = $format !== '' ? 'timing' : '';
        if (!$format && \preg_match('/\.(avif|webp|jpe?g|png|gif)$/iD', $url, $parts)) {
            $format = \strtolower($parts[1]);
            if ('jpg' === $format) $format = 'jpeg';
            $source = 'url';
        }
        return [
            'browser_image'=>\preg_replace('/\.helios\.(?:avif|webp)$/i', '', $asset ?: $original),
            'browser_slot'=>$slot, 'browser_format'=>$format, 'browser_format_source'=>$source,
        ];
    }

    private function record_baseline(array $run, array $report): void
    {
        $page = $report['page'];
        $sample = Delivery_Baseline::capture($report);
        if ('recheck' === $run['mode']) {
            $baseline = $run['baseline'];
            \wp_send_json_success(['html'=>Delivery_Baseline::comparison($page, $baseline['pages'][$page], $sample, \hash_equals($baseline['client'], $run['client']))]);
        }
        $active = \get_transient(self::KEY.'run_'.\get_current_user_id());
        if (!\is_array($active) || !\hash_equals($active['token'], $run['token'])) {
            \wp_send_json_error(['message'=>__('Expired or invalid page sample.', 'eidothea-image-optimizer')], 409);
        }
        $run['captured'][$page] = $sample;
        if (\count($run['captured']) < \count($run['pages'])) {
            \set_transient(self::KEY.'run_'.\get_current_user_id(), $run, 300);
            \wp_send_json_success(['html'=>'']);
        }
        if (!Delivery_Baseline::save($run)) {
            \wp_send_json_error(['message'=>__('The delivery baseline could not be saved.', 'eidothea-image-optimizer')], 500);
        }
        \delete_transient(self::KEY.'run_'.\get_current_user_id());
        \wp_send_json_success(['html'=>'', 'baseline'=>Delivery_Baseline::summary(Delivery_Baseline::get())]);
    }
    private static function number($value, int $max): float
    {
        return \is_numeric($value) ? \min($max, \max(0, (float) $value)) : 0.0;
    }

    private static function attachment(string $url): int
    {
        $id = (int) \attachment_url_to_postid($url);
        if (!$id) {
            $full = \preg_replace('/(?:-helios-responsive-\d+|-\d+x\d+)(?=\.[^.]+$)/', '', $url);
            $id = $full !== $url ? (int) \attachment_url_to_postid($full) : 0;
            if ($id) {
                $meta = \wp_get_attachment_metadata($id);
                $files = \array_column((array) ($meta['sizes'] ?? []), 'file');
                if (!\in_array(\rawurldecode(\wp_basename($url)), $files, true)) return 0;
            }
        }
        return $id;
    }

    /** Read actual selected-file dimensions. Browser naturalWidth may be density corrected. */
    private static function dimensions(string $url): array
    {
        if ('' === $url) return [];
        $uploads = \wp_get_upload_dir();
        $relative = \rawurldecode(\substr($url, \strlen(\rtrim($uploads['baseurl'], '/')) + 1));
        $file = $uploads['basedir'] . '/' . $relative;
        if (!\is_file($file) || \is_link($file)) return [];
        $dimensions = \wp_getimagesize($file);
        return $dimensions ? [(int) $dimensions[0], (int) $dimensions[1]] : [];
    }

    /** Treat recommendations as estimates; preserve crops, zoom assets and unknown geometry. */
    public static function sizing(array $observation, array $pixelSize, float $dpr, ?int $bytes): array
    {
        [$displayWidth, $displayHeight] = self::pair($observation['rendered'] ?? []);
        [$width, $height] = self::pair($pixelSize);
        $fit = $observation['backgroundFit'] ?? '';
        $isBackground = ($observation['kind'] ?? '') === 'background';
        if (!$displayWidth || !$displayHeight || !$width || !$height || !empty($observation['zoom']) || !empty($observation['artDirected'])) return [];
        if ($isBackground && !\in_array($fit, ['cover', 'contain'], true)) return [];
        $scaleX = $displayWidth / $width;
        $scaleY = $displayHeight / $height;
        if (!$isBackground && \abs($scaleX / $scaleY - 1) > 0.08) return [];
        $scale = ($fit === 'contain' ? \min($scaleX, $scaleY) : \max($scaleX, $scaleY)) * $dpr;
        $scale = \min(1.0, $scale);
        if ($scale > 0.8) return [];
        $need = (int) \ceil(\round($width * $scale, 6));
        $candidate = 0;
        foreach (\array_slice((array) ($observation['candidateWidths'] ?? []), 0, 32) as $value) {
            $value = (int) self::number($value, 100000);
            if ($value >= $need && $value < $width && (!$candidate || $value < $candidate)) $candidate = $value;
        }
        return ['pixels' => [(int) $width, (int) $height], 'target' => [$need, (int) \ceil(\round($height * $scale, 6))],
            'estimate' => $bytes === null ? null : (int) \round($bytes * (1 - $scale * $scale)), 'candidate' => $candidate,
            'sizes' => \is_string($observation['sizes'] ?? null) ? \substr(\sanitize_text_field($observation['sizes']), 0, 256) : ''];
    }

    private static function pair($pair): array
    {
        return \array_map(static function($n){return \is_numeric($n)?\max(0,\min(100000,(float)$n)):0;},\array_pad(\array_slice(\is_array($pair)?$pair:[],0,2),2,0));
    }
    /** One request per viewport. A second use can require the larger file. */
    public static function ranked_images(array $rows, int $viewport): array
    {
        $groups = [];
        foreach ($rows as $row) {
            if (($row['viewport'] ?? 0) !== $viewport || empty($row['browser_url'])) continue;
            $groups[$row['browser_url']][] = $row;
        }
        $ranked = [];
        foreach ($groups as $url => $uses) {
            $largest = null;
            foreach ($uses as $row) {
                if (empty($row['loaded']) || empty($row['browser_requested']) || empty($row['sizing']) || $row['kind'] !== 'img') continue 2;
                if (!$largest || $row['sizing']['target'][0] > $largest['sizing']['target'][0]) $largest = $row;
            }
            $size = $largest['sizing'];
            [$width, $height] = $size['pixels'];
            [$target, $high] = $size['target'];
            $excess = $width * $height - $target * $high;
            if ($excess <= 0) continue;
            $ranked[] = [
                'url' => $url, 'pixels' => $size['pixels'], 'target' => $size['target'],
                'rendered' => $largest['rendered'], 'excess' => $excess,
                'candidate' => $size['candidate'], 'sizes' => $size['sizes'],
                'bytes' => $largest['browser_encoded_bytes'],
            ];
        }
        usort($ranked, static function ($a, $b) {
            return ($b['excess'] <=> $a['excess']) ?: strcmp($a['url'], $b['url']);
        });
        return $ranked;
    }

    private static function advisor(array $ranked, array $sample): string
    {
        $html = '<section class="eidothea-advisor" data-viewport="' . (int) $sample['width'] . '">';
        $html .= '<h4>' . \esc_html__('Responsive Image Advisor', 'eidothea-image-optimizer') . '</h4>';
        /* translators: 1: frame width, 2: measured pixel density, 3: sizing density including the mobile minimum. */
        $html .= '<p>' . \esc_html(sprintf(__('%1$d px viewport · browser DPR %2$s× · sizing at %3$s×', 'eidothea-image-optimizer'),
            $sample['width'], \number_format_i18n($sample['dpr'], 2), \number_format_i18n($sample['target_dpr'], 2))) . '</p>';
        if (!$ranked) {
            $html .= '<p>' . \esc_html__('No oversized requests to rank in this sample. Unmeasured images are excluded.', 'eidothea-image-optimizer') . '</p>';
            return $html . '</section>';
        }
        $html .= '<p>' . \esc_html__('Ranked by excess pixels using the largest observed use of each file. Mobile targets allow at least 2× density. Preview only. Original URLs stay unchanged.', 'eidothea-image-optimizer') . '</p><ol>';
        foreach ($ranked as $item) {
            $html .= '<li><strong>' . \esc_html(\wp_basename($item['url'])) . '</strong>';
            /* translators: 1–2: selected file dimensions, 3–4: suggested dimensions, 5: excess pixels. */
            $html .= '<p class="eidothea-target">' . \esc_html(sprintf(__('%1$d × %2$d → %3$d × %4$d px · %5$s excess pixels', 'eidothea-image-optimizer'),
                $item['pixels'][0], $item['pixels'][1], $item['target'][0], $item['target'][1], \number_format_i18n($item['excess']))) . '</p>';
            /* translators: 1–2: measured CSS dimensions, 3: encoded size or unknown. */
            $html .= '<p>' . \esc_html(sprintf(__('Displayed at %1$d × %2$d CSS px · browser response %3$s', 'eidothea-image-optimizer'),
                $item['rendered'][0], $item['rendered'][1], $item['bytes'] ? \size_format($item['bytes'], 1) : __('unknown', 'eidothea-image-optimizer'))) . '</p>';
            if ($item['candidate']) {
                /* translators: %d: width descriptor already present in the selected source set. */
                $hint = sprintf(__('Review sizes first. The selected srcset already lists a %d px alternative.', 'eidothea-image-optimizer'), $item['candidate']);
            } else {
                $hint = __('Review the theme srcset for a smaller size. Keep the full image for larger layouts.', 'eidothea-image-optimizer');
            }
            $html .= '<p>' . \esc_html($hint) . '</p>';
            if ('' !== $item['sizes']) $html .= '<code>sizes="' . \esc_html($item['sizes']) . '"</code>';
            $html .= '</li>';
        }
        return $html . '</ol></section>';
    }

    private static function html(array $report): string
    {
        $html='<details open><summary>'.\esc_html($report['page'].' · '.\wp_date('Y-m-d H:i:s',$report['time'])).'</summary><p>'.\esc_html($report['scope']).'</p>';
        foreach (($report['viewports'] ?? [0 => []]) as $viewport => $sample) {
            if ($sample) {
                $ranked = self::ranked_images($report['rows'], (int) $viewport);
                $html .= self::advisor($ranked, $sample);
                $eligible = \array_column($ranked, 'target', 'url');
                /* translators: 1: sample viewport width in CSS pixels, 2: pixel density used for the size recommendation. */
                $html .= '<h4>' . \esc_html(\sprintf(__('Viewport: %1$d px · sizing at %2$s× density', 'eidothea-image-optimizer'), $viewport, \number_format_i18n($sample['target_dpr'], 1))) . '</h4>';
                $html .= '<p>' . self::lcp_html($sample) . '</p>';
            }
            foreach ($report['rows'] as $row) {
                if ((int) ($row['viewport'] ?? 0) !== $viewport) continue;
                if ($sample && 'img' === $row['kind']) {
                    $url = $row['browser_url'];
                    if (isset($eligible[$url]) && $eligible[$url] === ($row['sizing']['target'] ?? null)) {
                        unset($eligible[$url]);
                    } else {
                        $row['sizing'] = [];
                    }
                }
                $http=$row['http'];
                $bytes=$row['browser_encoded_bytes']===null?__('unknown','eidothea-image-optimizer'):\size_format($row['browser_encoded_bytes']);
                $response=isset($http['body_bytes'])?\size_format($http['body_bytes']):__('untested','eidothea-image-optimizer');
                $labels=['img'=>__('Image','eidothea-image-optimizer'),'inline_background'=>__('Inline background','eidothea-image-optimizer'),'sample_verified'=>__('Sample verified','eidothea-image-optimizer'),'untested'=>__('Untested','eidothea-image-optimizer'),'unavailable'=>__('Unavailable','eidothea-image-optimizer'),'unverified'=>__('Unverified','eidothea-image-optimizer')];
                $format=isset($http['format'])?\strtoupper($http['format']):__('unknown','eidothea-image-optimizer');
                $disk=$row['disk']?\strtoupper(\implode(' / ',\array_keys($row['disk']))):__('none found','eidothea-image-optimizer');
                /* translators: 1: browser response bytes or unknown, 2: available modern formats; second sentence: public probe format, size and result. */
                $html.='<div class="helios-audit-image"><p><strong>'.\esc_html($labels[$row['kind']]??$row['kind']).'</strong> <code>'.\esc_html($row['browser_url']?:__('Selection unknown or outside scope','eidothea-image-optimizer')).'</code><br>'.\esc_html($row['reason']).'</p><p>'.\esc_html(\sprintf(__('Browser response bytes: %1$s. Modern files on disk: %2$s.','eidothea-image-optimizer'),$bytes,$disk)).'<br>'.\esc_html(\sprintf(__('Separate public probe: %1$s · %2$s · %3$s.','eidothea-image-optimizer'),$format,$response,$labels[$http['state']]??$http['state'])).'</p>'.self::recommendations($row).'<details><summary>'.\esc_html__('Detailed request evidence','eidothea-image-optimizer').'</summary><pre>'.\esc_html(\wp_json_encode($row,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)).'</pre></details></div>';
            }
        }
        if (!$report['rows']) $html.='<p>'.\esc_html__('No images observed within this sample. Content is untested.','eidothea-image-optimizer').'</p>';
        return $html.'</details>';
    }
    private static function lcp_html(array $sample): string
    {
        if ($sample['lcp'] === 'unknown') return \esc_html__('LCP was not observed in this browser sample.', 'eidothea-image-optimizer');
        /* translators: %s: lab observation time, in seconds. */
        $message = $sample['lcp'] === 'text' ? __('Observed LCP: text at %s s.', 'eidothea-image-optimizer') : __('Observed LCP: image at %s s.', 'eidothea-image-optimizer');
        return \esc_html(\sprintf($message, \number_format_i18n($sample['time'] / 1000, 2)));
    }

    private static function recommendations(array $row): string
    {
        $html = '';
        $size = $row['sizing'] ?? [];
        if ($size) {
            /* translators: 1 and 2: selected file width and height; 3 and 4: suggested width and height. */
            $html .= '<p>' . \esc_html(\sprintf(__('Oversized image: %1$d × %2$d px. Aim for %3$d × %4$d px here.', 'eidothea-image-optimizer'), ...\array_merge($size['pixels'], $size['target']))) . '</p>';
            if ($size['estimate'] !== null) {
                /* translators: %s: approximate byte savings based on a pixel-area estimate. */
                $html .= '<p>' . \esc_html(\sprintf(__('Potential saving: about %s. Actual savings depend on encoding.', 'eidothea-image-optimizer'), \size_format($size['estimate']))) . '</p>';
            }
            if ($size['candidate']) {
                /* translators: %d: existing smaller responsive image candidate width in pixels. */
                $html .= '<p>' . \esc_html(\sprintf(__('A %d px candidate is already listed. Check whether sizes matches the displayed width.', 'eidothea-image-optimizer'), $size['candidate'])) . '</p>';
            } elseif ($row['kind'] === 'img') {
                $html .= '<p>' . \esc_html__('No smaller suitable candidate was observed. Review responsive sizes for this image.', 'eidothea-image-optimizer') . '</p>';
                $html .= self::preview((int) $row['attachment'], $size['target'][0]);
            }
        }
        if (!empty($row['lcp'])) {
            $lcp = $row['lcp'];
            if ($lcp['lazy']) $html .= '<p>' . \esc_html__('This LCP image uses lazy loading. Test eager loading on this image only.', 'eidothea-image-optimizer') . '</p>';
            if ($lcp['discovery'] >= 250 && !$lcp['high']) $html .= '<p>' . \esc_html__('This LCP image was requested late. Check how it is discovered before testing fetchpriority or preload. Check for an existing preload first.', 'eidothea-image-optimizer') . '</p>';
            if ('conflict' === ($lcp['preload'] ?? '')) {
                $html .= '<p>' . \esc_html__('A preload downloaded a different version of this image at this viewport. Check the theme’s image preload.', 'eidothea-image-optimizer') . '</p>';
            } elseif ('duplicate' === ($lcp['preload'] ?? '')) {
                $html .= '<p>' . \esc_html__('The browser downloaded this image more than once, including a preload. Check the theme’s image preload.', 'eidothea-image-optimizer') . '</p>';
            }
            /* translators: 1: discovery delay, 2: request duration, 3: render delay, in milliseconds. */
            if ($lcp['measured']) $html .= '<details><summary>' . \esc_html__('LCP timing details', 'eidothea-image-optimizer') . '</summary><p>' . \esc_html(\sprintf(__('Discovery: %1$d ms · request: %2$d ms · render delay: %3$d ms', 'eidothea-image-optimizer'), $lcp['discovery'], $lcp['download'], $lcp['render_delay'])) . '</p></details>';
        }
        return $html;
    }

    public static function render(): void
    {
        if (!\current_user_can('manage_options')) return;
        $baseline = Delivery_Baseline::get();
        ?>
        <details class="helios-note helios-help helios-delivery-diagnostics" id="eidothea-cache">
            <summary><?php \esc_html_e('Cache Intelligence', 'eidothea-image-optimizer'); ?></summary>
            <p><?php \esc_html_e('Compare a published page with and without sign-in cookies. This checks local image references in HTML, ignoring query strings, scripts and CSS. No cache is purged.', 'eidothea-image-optimizer'); ?></p>
            <label for="eidothea-cache-url"><?php \esc_html_e('Page to compare', 'eidothea-image-optimizer'); ?></label>
            <input id="eidothea-cache-url" class="large-text" type="text" inputmode="url" maxlength="2048" value="<?php echo \esc_attr(\home_url('/')); ?>">
            <p><button id="eidothea-cache-check" type="button" class="button"><?php \esc_html_e('Compare image references', 'eidothea-image-optimizer'); ?></button>
                <button id="eidothea-cache-recheck" type="button" class="button" hidden><?php \esc_html_e('Recheck after purge', 'eidothea-image-optimizer'); ?></button></p>
            <div id="eidothea-cache-result" role="status" aria-live="polite"></div>
        </details>
        <details class="helios-note helios-help helios-delivery-diagnostics" id="helios-page-audit">
            <summary><?php \esc_html_e('Check delivery on selected pages', 'eidothea-image-optimizer'); ?></summary>
            <p><?php \esc_html_e('See which images this browser selects and compare them with a separate public check. Review image sizes and LCP at mobile and desktop widths.', 'eidothea-image-optimizer'); ?></p>
            <p><strong><?php \esc_html_e('Responsive Image Advisor', 'eidothea-image-optimizer'); ?></strong> · <?php \esc_html_e('Run the page check to compare image requests at mobile and desktop widths.', 'eidothea-image-optimizer'); ?></p>
            <ol class="helios-steps">
                <li><?php \esc_html_e('Enter up to 3 published page URLs from this site, one per line.', 'eidothea-image-optimizer'); ?></li>
                <li><?php \esc_html_e('Click Check selected pages and wait for the results.', 'eidothea-image-optimizer'); ?></li>
                <li><?php \esc_html_e('Review any original-format images. If you change delivery or clear caches, run the check again.', 'eidothea-image-optimizer'); ?></li>
            </ol>
            <p class="helios-description"><?php \esc_html_e('Pages load normally while you are signed in, including their third-party assets. Choose pages you trust.', 'eidothea-image-optimizer'); ?></p>
            <details class="helios-help"><summary><?php \esc_html_e('How the page check works', 'eidothea-image-optimizer'); ?></summary>
                <p><?php \esc_html_e('Each viewport loads in a same-site frame for up to 10 seconds. LCP is a lab observation. The separate public check allows 12 uploads URLs, 2 MB per response and 12 seconds per page.', 'eidothea-image-optimizer'); ?></p>
            </details>
            <label class="screen-reader-text" for="helios-audit-pages"><?php \esc_html_e('Published page URLs', 'eidothea-image-optimizer'); ?></label>
            <textarea id="helios-audit-pages" rows="3" class="large-text"><?php echo \esc_textarea(\home_url('/')); ?></textarea>
            <p><button type="button" class="button" id="helios-audit-start"><?php \esc_html_e('Check selected pages', 'eidothea-image-optimizer'); ?></button> <span id="helios-audit-status" role="status" aria-live="polite"></span></p>
            <div id="helios-audit-results">
                <?php // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() builds escaped HTML, including every stored field. ?>
                <?php foreach ((array)\get_transient(self::KEY.\get_current_user_id()) as $report) if (\is_array($report)) echo self::html($report); // Escaped by html(). ?>
            </div>
            <section id="helios-baseline">
                <h3><?php \esc_html_e('Delivery baseline', 'eidothea-image-optimizer'); ?></h3>
                <p><?php \esc_html_e('Save the current sample, then recheck the same pages after a change to your theme, CDN or cache.', 'eidothea-image-optimizer'); ?></p>
                <p><?php \esc_html_e('Saving again replaces the previous baseline.', 'eidothea-image-optimizer'); ?></p>
                <details class="helios-help"><summary><?php \esc_html_e('Sample scope and retention', 'eidothea-image-optimizer'); ?></summary>
                    <p><?php \esc_html_e('Eidothea keeps one dated baseline on this site for up to 30 days. It samples up to six images per viewport on each of three pages. Use the same browser and device for a comparable recheck.', 'eidothea-image-optimizer'); ?></p>
                    <p><?php \esc_html_e('Browser observations are separate from anonymous HTTP probes. These manual checks do not measure visitor traffic, change images or clear caches.', 'eidothea-image-optimizer'); ?></p>
                </details>
                <div id="helios-baseline-summary">
                    <?php echo Delivery_Baseline::summary($baseline); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- summary() escapes every value. ?>
                </div>
                <p class="helios-baseline-actions">
                    <button id="helios-baseline-save" type="button" class="button"><?php \esc_html_e('Check and save baseline', 'eidothea-image-optimizer'); ?></button>
                    <button id="helios-baseline-recheck" type="button" class="button" <?php \disabled(!$baseline); ?>><?php \esc_html_e('Recheck saved pages', 'eidothea-image-optimizer'); ?></button>
                    <button id="helios-baseline-remove" type="button" class="button" <?php \disabled(!$baseline); ?>><?php \esc_html_e('Remove baseline', 'eidothea-image-optimizer'); ?></button>
                </p>
                <p id="helios-baseline-status" role="status" aria-live="polite"></p>
                <div id="helios-baseline-results"></div>
            </section>
            <div id="helios-audit-frame"></div>
        </details>
        <?php
    }
}
