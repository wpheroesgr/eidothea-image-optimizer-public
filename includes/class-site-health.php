<?php

namespace WPHeroes\Kirke;

\defined('ABSPATH') || exit;

class Site_Health
{
    public function register_hooks(): void
    {
        \add_filter('site_status_tests', [$this, 'register_tests']);
        \add_filter('debug_information', [$this, 'register_debug_information']);
    }

    /**
     * @param array<string, mixed> $tests
     * @return array<string, mixed>
     */
    public function register_tests(array $tests): array
    {
        $tests['direct']['helios_capabilities'] = [
            'label' => __('Kirke image support', 'kirke-image-optimizer'),
            'test'  => [$this, 'capabilities_test'],
        ];

        $tests['direct']['helios_backup_access'] = [
            'label' => __('Kirke original backups', 'kirke-image-optimizer'),
            'test'  => [$this, 'backup_access_test'],
        ];

        return $tests;
    }

    /** @return array<string, mixed> */
    public function backup_access_test(): array
    {
        $status = Backup_Access::check();
        $labels = [
            'protected' => __('Visitors cannot open original image backups', 'kirke-image-optimizer'),
            'exposed'   => __('Visitors can open original image backups', 'kirke-image-optimizer'),
            'broken'    => __('The uploads folder returns a server error', 'kirke-image-optimizer'),
        ];

        return [
            'label'       => $labels[$status] ?? __('Access to original image backups could not be checked', 'kirke-image-optimizer'),
            'status'      => 'protected' === $status ? 'good' : ('unknown' === $status ? 'recommended' : 'critical'),
            'badge'       => ['label' => __('Security', 'kirke-image-optimizer'), 'color' => 'blue'],
            'description' => '<p>' . \esc_html__('Originals can contain private details such as where a photo was taken. Kirke blocks them on Apache and LiteSpeed. Other servers need a rule, shown on the Kirke settings page.', 'kirke-image-optimizer') . '</p>',
            'test'        => 'helios_backup_access',
        ];
    }

    /** @return array<string, mixed> */
    public function capabilities_test(): array
    {
        $report = Server_Environment::report();
        $description = $report['issues'] ? Server_Environment::issues_html($report) : '<p>' . \esc_html__('Required and recommended server checks passed.', 'kirke-image-optimizer') . '</p>';
        $description .= '<p><a href="' . \esc_url(Server_Environment::instructions_url()) . '">' . \esc_html__('View activation instructions and recheck server', 'kirke-image-optimizer') . '</a></p>';
        return [
            'label'       => 'good' === $report['status']
                ? __('Kirke server checks passed', 'kirke-image-optimizer')
                : ('critical' === $report['status'] ? __('Kirke is missing required server support', 'kirke-image-optimizer') : __('Kirke found recommended server improvements', 'kirke-image-optimizer')),
            'status'      => $report['status'],
            'badge'       => ['label' => __('Performance', 'kirke-image-optimizer'), 'color' => 'blue'],
            'description' => $description,
            'test'        => 'helios_capabilities',
        ];
    }

    /**
     * @param array<string, mixed> $info
     * @return array<string, mixed>
     */
    public function register_debug_information(array $info): array
    {
        $capabilities = Converter::get_capabilities();
        $fields = ['delivery' => ['label' => __('Delivery', 'kirke-image-optimizer'), 'value' => Settings::delivery_mode()]];
        foreach (['engine', 'imagick', 'gd', 'webp', 'avif', 'imagick_webp', 'imagick_avif'] as $key) {
            $value = $capabilities[$key];
            $fields[$key] = ['label' => $key, 'value' => \is_bool($value) ? ($value ? __('Yes', 'kirke-image-optimizer') : __('No', 'kirke-image-optimizer')) : (string) $value];
        }
        $fields['server_issues'] = ['label' => __('Missing or limited features', 'kirke-image-optimizer'), 'value' => \implode(', ', \array_keys(Server_Environment::report()['issues']))];
        $info['kirke-image-optimizer'] = ['label' => 'Kirke Image Optimizer', 'fields' => $fields];

        return $info;
    }
}
