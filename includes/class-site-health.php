<?php

namespace WPHeroes\Helios;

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
            'label' => __('Helios image support', 'helios-images'),
            'test'  => [$this, 'capabilities_test'],
        ];

        $tests['direct']['helios_backup_access'] = [
            'label' => __('Helios original backups', 'helios-images'),
            'test'  => [$this, 'backup_access_test'],
        ];

        return $tests;
    }

    /** @return array<string, mixed> */
    public function backup_access_test(): array
    {
        $status = Backup_Access::check();
        $labels = [
            'protected' => __('Visitors cannot open original image backups', 'helios-images'),
            'exposed'   => __('Visitors can open original image backups', 'helios-images'),
            'broken'    => __('The uploads folder returns a server error', 'helios-images'),
        ];

        return [
            'label'       => $labels[$status] ?? __('Access to original image backups could not be checked', 'helios-images'),
            'status'      => 'protected' === $status ? 'good' : ('unknown' === $status ? 'recommended' : 'critical'),
            'badge'       => ['label' => __('Security', 'helios-images'), 'color' => 'blue'],
            'description' => '<p>' . \esc_html__('Originals can contain private details such as where a photo was taken. Helios blocks them on Apache and LiteSpeed. Other servers need a rule, shown on the Helios settings page.', 'helios-images') . '</p>',
            'test'        => 'helios_backup_access',
        ];
    }

    /** @return array<string, mixed> */
    public function capabilities_test(): array
    {
        $report = Server_Environment::report();
        $description = $report['issues'] ? Server_Environment::issues_html($report) : '<p>' . \esc_html__('Required and recommended server checks passed.', 'helios-images') . '</p>';
        $description .= '<p><a href="' . \esc_url(Server_Environment::instructions_url()) . '">' . \esc_html__('View activation instructions and recheck server', 'helios-images') . '</a></p>';
        return [
            'label'       => 'good' === $report['status']
                ? __('Helios server checks passed', 'helios-images')
                : ('critical' === $report['status'] ? __('Helios is missing required server support', 'helios-images') : __('Helios found recommended server improvements', 'helios-images')),
            'status'      => $report['status'],
            'badge'       => ['label' => __('Performance', 'helios-images'), 'color' => 'blue'],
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
        $fields = ['delivery' => ['label' => __('Delivery', 'helios-images'), 'value' => Settings::delivery_mode()]];
        foreach (['engine', 'imagick', 'gd', 'webp', 'avif', 'imagick_webp', 'imagick_avif'] as $key) {
            $value = $capabilities[$key];
            $fields[$key] = ['label' => $key, 'value' => \is_bool($value) ? ($value ? __('Yes', 'helios-images') : __('No', 'helios-images')) : (string) $value];
        }
        $fields['server_issues'] = ['label' => __('Missing or limited features', 'helios-images'), 'value' => \implode(', ', \array_keys(Server_Environment::report()['issues']))];
        $info['helios-images'] = ['label' => 'Helios Image Optimizer', 'fields' => $fields];

        return $info;
    }
}
