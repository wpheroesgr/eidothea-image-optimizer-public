<?php
namespace WPHeroes\Eidothea;
\defined('ABSPATH') || exit;

/** Authenticated, bounded operations for automation; cookie auth also requires WP's REST nonce. */
class Rest
{
    private Converter $converter;
    private Settings $settings;

    public function __construct(Converter $converter, Settings $settings)
    {
        $this->converter = $converter;
        $this->settings = $settings;
    }

    public function register(): void
    {
        $permission = static function (): bool { return \current_user_can('manage_options'); };
        \register_rest_route('helios/v1', '/status', [
            'methods' => 'GET', 'permission_callback' => $permission,
            'callback' => function () { return ['server' => Converter::get_capabilities(), 'library' => $this->settings->get_media_counts()]; },
        ]);
        \register_rest_route('helios/v1', '/optimize', [
            'methods' => 'POST', 'permission_callback' => $permission,
            'args' => ['ids' => ['required' => true, 'type' => 'array', 'minItems' => 1, 'maxItems' => 1, 'items' => ['type' => 'integer', 'minimum' => 1]]],
            'callback' => function ($request) {
                $id = (int) $request['ids'][0];
                if ('attachment' !== \get_post_type($id) || ! \current_user_can('edit_post', $id)) {
                    return new \WP_Error('helios_denied', __('Attachment is not editable.', 'eidothea-image-optimizer'), ['status' => 403]);
                }
                $ok = $this->converter->optimize_step($id);
                $outcome = $this->converter->get_last_outcome();
                if ($ok && 'pending' !== $outcome) {
                    Page_Cache::request_purge();
                }
                return ['id' => $id, 'ok' => $ok, 'outcome' => $outcome, 'reason' => $this->converter->get_last_reason(), 'report' => $this->converter->get_attachment_report($id)];
            },
        ]);
    }
}
