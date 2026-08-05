<?php

if (!defined('ABSPATH')) {
    exit;
}

final class Selective_Proxy_Logger
{
    private const OPTION_KEY = 'spl_proxy_settings';
    private const DB_VERSION_KEY = 'spl_proxy_db_version';
    private const DB_VERSION = '1.0.0';

    private static ?self $instance = null;

    /** @var array<string,array<int,array<string,mixed>>> */
    private array $request_state = array();

    public static function instance(): self
    {
        if (null === self::$instance) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    private function __construct()
    {
        add_filter('pre_http_request', array($this, 'track_request_start'), PHP_INT_MIN, 3);
        add_action('http_api_curl', array($this, 'configure_curl_proxy'), 10, 3);
        add_action('http_api_debug', array($this, 'log_http_result'), 10, 5);

        add_action('admin_menu', array($this, 'register_admin_menu'));
        add_action('admin_init', array($this, 'register_settings'));
        add_action('admin_post_spl_proxy_test', array($this, 'handle_proxy_test'));
        add_action('admin_post_spl_proxy_clear_logs', array($this, 'handle_clear_logs'));

        add_filter('plugin_action_links_' . plugin_basename(SPL_PROXY_FILE), array($this, 'plugin_action_links'));
    }

    public static function activate(): void
    {
        global $wpdb;

        $table = self::table_name();
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            created_at datetime NOT NULL,
            host varchar(255) NOT NULL,
            url text NOT NULL,
            method varchar(12) NOT NULL DEFAULT 'GET',
            route_status varchar(32) NOT NULL,
            result_status varchar(32) NOT NULL,
            http_code smallint(5) unsigned NULL,
            duration_ms int(10) unsigned NULL,
            transport varchar(120) NULL,
            error_message text NULL,
            PRIMARY KEY  (id),
            KEY created_at (created_at),
            KEY host (host(191)),
            KEY route_status (route_status),
            KEY result_status (result_status)
        ) {$charset_collate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);

        add_option(self::OPTION_KEY, self::default_settings(), '', false);
        update_option(self::DB_VERSION_KEY, self::DB_VERSION, false);
    }

    public static function uninstall(): void
    {
        $settings = get_option(self::OPTION_KEY, array());
        $delete_data = !empty($settings['delete_data_on_uninstall']);

        if (!$delete_data) {
            return;
        }

        global $wpdb;
        $wpdb->query('DROP TABLE IF EXISTS ' . self::table_name()); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        delete_option(self::OPTION_KEY);
        delete_option(self::DB_VERSION_KEY);
    }

    private static function table_name(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'spl_proxy_logs';
    }

    private static function default_settings(): array
    {
        return array(
            'enabled'                  => 0,
            'proxy_host'               => '',
            'proxy_port'               => 3128,
            'proxy_type'               => 'http',
            'proxy_username'           => '',
            'proxy_password'           => '',
            'domain_patterns'          => "api.wordpress.org\ndownloads.wordpress.org\n*.wordpress.org",
            'log_enabled'              => 1,
            'log_bypassed'             => 1,
            'retention_days'           => 14,
            'delete_data_on_uninstall' => 0,
        );
    }

    private function settings(): array
    {
        return wp_parse_args(get_option(self::OPTION_KEY, array()), self::default_settings());
    }

    public function track_request_start($preempt, array $parsed_args, string $url)
    {
        $host = $this->extract_host($url);
        $matched = $this->should_proxy_host($host);
        $settings = $this->settings();

        $state = array(
            'started_at'    => microtime(true),
            'host'          => $host,
            'method'        => strtoupper((string) ($parsed_args['method'] ?? 'GET')),
            'matched'       => $matched,
            'proxy_applied' => false,
            'route_status'  => (!$settings['enabled'] ? 'disabled' : ($matched ? 'matched_pending' : 'bypassed')),
        );

        $this->push_state($url, $state);

        return $preempt;
    }

    public function configure_curl_proxy($handle, array $parsed_args, string $url): void
    {
        $settings = $this->settings();
        if (empty($settings['enabled'])) {
            $this->update_latest_state($url, array('route_status' => 'disabled'));
            return;
        }

        $host = $this->extract_host($url);
        if (!$this->should_proxy_host($host)) {
            $this->update_latest_state($url, array('route_status' => 'bypassed'));
            return;
        }

        $proxy_host = trim((string) $settings['proxy_host']);
        $proxy_port = absint($settings['proxy_port']);

        if ('' === $proxy_host || $proxy_port < 1 || $proxy_port > 65535) {
            $this->update_latest_state($url, array('route_status' => 'invalid_configuration'));
            return;
        }

        curl_setopt($handle, CURLOPT_PROXY, $proxy_host);
        curl_setopt($handle, CURLOPT_PROXYPORT, $proxy_port);

        $proxy_type = (string) $settings['proxy_type'];
        if ('socks5h' === $proxy_type && defined('CURLPROXY_SOCKS5_HOSTNAME')) {
            curl_setopt($handle, CURLOPT_PROXYTYPE, CURLPROXY_SOCKS5_HOSTNAME);
        } elseif ('socks5' === $proxy_type && defined('CURLPROXY_SOCKS5')) {
            curl_setopt($handle, CURLOPT_PROXYTYPE, CURLPROXY_SOCKS5);
        } else {
            curl_setopt($handle, CURLOPT_PROXYTYPE, CURLPROXY_HTTP);
        }

        $username = (string) $settings['proxy_username'];
        $password = (string) $settings['proxy_password'];
        if ('' !== $username || '' !== $password) {
            curl_setopt($handle, CURLOPT_PROXYUSERPWD, $username . ':' . $password);
        }

        curl_setopt($handle, CURLOPT_CONNECTTIMEOUT, min(30, max(3, (int) ($parsed_args['timeout'] ?? 10))));

        $this->update_latest_state($url, array(
            'proxy_applied' => true,
            'route_status'  => 'proxy_applied',
        ));
    }

    public function log_http_result($response, string $context, string $class, array $parsed_args, string $url): void
    {
        if ('response' !== $context) {
            return;
        }

        $settings = $this->settings();
        if (empty($settings['log_enabled'])) {
            $this->pop_state($url);
            return;
        }

        $state = $this->pop_state($url) ?: array(
            'started_at'    => microtime(true),
            'host'          => $this->extract_host($url),
            'method'        => strtoupper((string) ($parsed_args['method'] ?? 'GET')),
            'matched'       => $this->should_proxy_host($this->extract_host($url)),
            'proxy_applied' => false,
            'route_status'  => 'unknown',
        );

        if ('bypassed' === $state['route_status'] && empty($settings['log_bypassed'])) {
            return;
        }

        $is_error = is_wp_error($response);
        $http_code = null;
        $error_message = null;

        if ($is_error) {
            $result_status = 'failed';
            $error_message = $response->get_error_message();
        } else {
            $http_code = (int) wp_remote_retrieve_response_code($response);
            $result_status = ($http_code >= 200 && $http_code < 400) ? 'success' : 'http_error';
        }

        if (!empty($state['matched']) && empty($state['proxy_applied']) && 'invalid_configuration' !== $state['route_status'] && !empty($settings['enabled'])) {
            $state['route_status'] = 'proxy_not_applied';
        }

        $duration_ms = max(0, (int) round((microtime(true) - (float) $state['started_at']) * 1000));

        $this->insert_log(array(
            'created_at'    => current_time('mysql', true),
            'host'          => (string) $state['host'],
            'url'           => esc_url_raw($url),
            'method'        => (string) $state['method'],
            'route_status'  => (string) $state['route_status'],
            'result_status' => $result_status,
            'http_code'     => $http_code,
            'duration_ms'   => $duration_ms,
            'transport'     => sanitize_text_field($class),
            'error_message' => $error_message,
        ));

        $this->maybe_cleanup_logs();
    }

    private function insert_log(array $data): void
    {
        global $wpdb;
        $wpdb->insert(
            self::table_name(),
            $data,
            array('%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s')
        );
    }

    private function maybe_cleanup_logs(): void
    {
        if (wp_rand(1, 100) !== 1) {
            return;
        }

        $settings = $this->settings();
        $days = max(1, min(365, absint($settings['retention_days'])));

        global $wpdb;
        $table = self::table_name();
        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$table} WHERE created_at < (UTC_TIMESTAMP() - INTERVAL %d DAY)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $days
            )
        );
    }

    private function should_proxy_host(string $host): bool
    {
        if ('' === $host || $this->is_local_host($host)) {
            return false;
        }

        $patterns = $this->domain_patterns();
        foreach ($patterns as $pattern) {
            if ($this->host_matches_pattern($host, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /** @return string[] */
    private function domain_patterns(): array
    {
        $settings = $this->settings();
        $lines = preg_split('/\R+/', (string) $settings['domain_patterns']) ?: array();
        $patterns = array();

        foreach ($lines as $line) {
            $line = strtolower(trim($line));
            if ('' === $line || str_starts_with($line, '#')) {
                continue;
            }

            if (str_contains($line, '://')) {
                $line = (string) wp_parse_url($line, PHP_URL_HOST);
            }

            $line = trim($line, " \t\n\r\0\x0B/.");
            if ('' !== $line) {
                $patterns[] = $line;
            }
        }

        return array_values(array_unique($patterns));
    }

    private function host_matches_pattern(string $host, string $pattern): bool
    {
        $host = strtolower(rtrim($host, '.'));
        $pattern = strtolower(rtrim($pattern, '.'));

        if (str_starts_with($pattern, '*.')) {
            $base = substr($pattern, 2);
            return $host === $base || str_ends_with($host, '.' . $base);
        }

        return hash_equals($pattern, $host);
    }

    private function is_local_host(string $host): bool
    {
        $host = strtolower($host);
        $site_host = strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));

        if ($host === $site_host || in_array($host, array('localhost', '127.0.0.1', '::1'), true)) {
            return true;
        }

        return str_ends_with($host, '.local') || str_ends_with($host, '.test');
    }

    private function extract_host(string $url): string
    {
        return strtolower((string) wp_parse_url($url, PHP_URL_HOST));
    }

    private function push_state(string $url, array $state): void
    {
        $key = md5($url);
        if (!isset($this->request_state[$key])) {
            $this->request_state[$key] = array();
        }
        $this->request_state[$key][] = $state;
    }

    private function update_latest_state(string $url, array $changes): void
    {
        $key = md5($url);
        if (empty($this->request_state[$key])) {
            $this->push_state($url, array_merge(array(
                'started_at' => microtime(true),
                'host'       => $this->extract_host($url),
                'method'     => 'GET',
                'matched'    => $this->should_proxy_host($this->extract_host($url)),
            ), $changes));
            return;
        }

        $index = count($this->request_state[$key]) - 1;
        $this->request_state[$key][$index] = array_merge($this->request_state[$key][$index], $changes);
    }

    private function pop_state(string $url): ?array
    {
        $key = md5($url);
        if (empty($this->request_state[$key])) {
            return null;
        }

        $state = array_pop($this->request_state[$key]);
        if (empty($this->request_state[$key])) {
            unset($this->request_state[$key]);
        }

        return $state;
    }

    public function register_admin_menu(): void
    {
        add_menu_page(
            'Selective Proxy',
            'Selective Proxy',
            'manage_options',
            'spl-proxy',
            array($this, 'render_settings_page'),
            'dashicons-randomize',
            80
        );

        add_submenu_page('spl-proxy', 'تنظیمات پراکسی', 'تنظیمات', 'manage_options', 'spl-proxy', array($this, 'render_settings_page'));
        add_submenu_page('spl-proxy', 'لاگ درخواست‌ها', 'لاگ‌ها', 'manage_options', 'spl-proxy-logs', array($this, 'render_logs_page'));
    }

    public function register_settings(): void
    {
        register_setting('spl_proxy_group', self::OPTION_KEY, array($this, 'sanitize_settings'));
    }

    public function sanitize_settings($input): array
    {
        $old = $this->settings();
        $input = is_array($input) ? $input : array();

        $password = isset($input['proxy_password']) ? (string) $input['proxy_password'] : '';
        if ('********' === $password || '' === $password) {
            $password = (string) $old['proxy_password'];
        }

        return array(
            'enabled'                  => empty($input['enabled']) ? 0 : 1,
            'proxy_host'               => sanitize_text_field((string) ($input['proxy_host'] ?? '')),
            'proxy_port'               => min(65535, max(1, absint($input['proxy_port'] ?? 3128))),
            'proxy_type'               => in_array(($input['proxy_type'] ?? ''), array('http', 'socks5', 'socks5h'), true) ? $input['proxy_type'] : 'http',
            'proxy_username'           => sanitize_text_field((string) ($input['proxy_username'] ?? '')),
            'proxy_password'           => sanitize_text_field($password),
            'domain_patterns'          => sanitize_textarea_field((string) ($input['domain_patterns'] ?? '')),
            'log_enabled'              => empty($input['log_enabled']) ? 0 : 1,
            'log_bypassed'             => empty($input['log_bypassed']) ? 0 : 1,
            'retention_days'           => min(365, max(1, absint($input['retention_days'] ?? 14))),
            'delete_data_on_uninstall' => empty($input['delete_data_on_uninstall']) ? 0 : 1,
        );
    }

    public function render_settings_page(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $settings = $this->settings();
        $notice = isset($_GET['spl_notice']) ? sanitize_key(wp_unslash($_GET['spl_notice'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        ?>
        <div class="wrap" dir="rtl">
            <h1>Selective Proxy & HTTP Logger</h1>
            <?php $this->render_notice($notice); ?>
            <p>فقط دامنه‌هایی که در فهرست زیر قرار دارند، از پراکسی عبور داده می‌شوند. دامنه خود سایت و آدرس‌های محلی همیشه مستقیماً متصل می‌شوند.</p>
            <div class="notice notice-warning inline"><p><strong>نکته:</strong> افزونه درخواست‌های WordPress HTTP API را کنترل می‌کند. درخواست‌های cURL خام یا کتابخانه‌های مستقل ممکن است قابل کنترل یا ثبت نباشند.</p></div>

            <form method="post" action="options.php">
                <?php settings_fields('spl_proxy_group'); ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row">فعال‌سازی</th>
                        <td><label><input type="checkbox" name="<?php echo esc_attr(self::OPTION_KEY); ?>[enabled]" value="1" <?php checked($settings['enabled'], 1); ?>> پراکسی انتخابی فعال باشد</label></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="spl_proxy_host">آدرس پراکسی</label></th>
                        <td><input id="spl_proxy_host" class="regular-text" dir="ltr" name="<?php echo esc_attr(self::OPTION_KEY); ?>[proxy_host]" value="<?php echo esc_attr($settings['proxy_host']); ?>" placeholder="proxy.example.com"></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="spl_proxy_port">پورت</label></th>
                        <td><input id="spl_proxy_port" type="number" min="1" max="65535" name="<?php echo esc_attr(self::OPTION_KEY); ?>[proxy_port]" value="<?php echo esc_attr($settings['proxy_port']); ?>"></td>
                    </tr>
                    <tr>
                        <th scope="row">نوع پراکسی</th>
                        <td>
                            <select name="<?php echo esc_attr(self::OPTION_KEY); ?>[proxy_type]">
                                <option value="http" <?php selected($settings['proxy_type'], 'http'); ?>>HTTP / HTTPS CONNECT</option>
                                <option value="socks5" <?php selected($settings['proxy_type'], 'socks5'); ?>>SOCKS5</option>
                                <option value="socks5h" <?php selected($settings['proxy_type'], 'socks5h'); ?>>SOCKS5 Hostname DNS</option>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="spl_proxy_username">نام کاربری</label></th>
                        <td><input id="spl_proxy_username" class="regular-text" dir="ltr" autocomplete="off" name="<?php echo esc_attr(self::OPTION_KEY); ?>[proxy_username]" value="<?php echo esc_attr($settings['proxy_username']); ?>"></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="spl_proxy_password">رمز عبور</label></th>
                        <td><input id="spl_proxy_password" type="password" class="regular-text" dir="ltr" autocomplete="new-password" name="<?php echo esc_attr(self::OPTION_KEY); ?>[proxy_password]" value="<?php echo empty($settings['proxy_password']) ? '' : '********'; ?>"><p class="description">برای حفظ رمز فعلی، این مقدار را تغییر ندهید.</p></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="spl_domain_patterns">دامنه‌های عبوری</label></th>
                        <td>
                            <textarea id="spl_domain_patterns" class="large-text code" dir="ltr" rows="12" name="<?php echo esc_attr(self::OPTION_KEY); ?>[domain_patterns]" placeholder="api.example.com&#10;*.example.org"><?php echo esc_textarea($settings['domain_patterns']); ?></textarea>
                            <p class="description">در هر خط یک دامنه. wildcard مانند <code>*.openai.com</code> پشتیبانی می‌شود. خطوط با # نادیده گرفته می‌شوند.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">ثبت لاگ</th>
                        <td>
                            <label><input type="checkbox" name="<?php echo esc_attr(self::OPTION_KEY); ?>[log_enabled]" value="1" <?php checked($settings['log_enabled'], 1); ?>> ثبت نتیجه درخواست‌ها</label><br>
                            <label><input type="checkbox" name="<?php echo esc_attr(self::OPTION_KEY); ?>[log_bypassed]" value="1" <?php checked($settings['log_bypassed'], 1); ?>> درخواست‌های خارج از فهرست هم ثبت شوند</label>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="spl_retention_days">نگهداری لاگ</label></th>
                        <td><input id="spl_retention_days" type="number" min="1" max="365" name="<?php echo esc_attr(self::OPTION_KEY); ?>[retention_days]" value="<?php echo esc_attr($settings['retention_days']); ?>"> روز</td>
                    </tr>
                    <tr>
                        <th scope="row">حذف اطلاعات</th>
                        <td><label><input type="checkbox" name="<?php echo esc_attr(self::OPTION_KEY); ?>[delete_data_on_uninstall]" value="1" <?php checked($settings['delete_data_on_uninstall'], 1); ?>> هنگام حذف افزونه، تنظیمات و تمام لاگ‌ها پاک شوند</label></td>
                    </tr>
                </table>
                <?php submit_button('ذخیره تنظیمات'); ?>
            </form>

            <hr>
            <h2>تست درخواست</h2>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field('spl_proxy_test'); ?>
                <input type="hidden" name="action" value="spl_proxy_test">
                <input type="url" required class="regular-text" dir="ltr" name="test_url" value="https://api.wordpress.org/" placeholder="https://api.wordpress.org/">
                <?php submit_button('اجرای تست', 'secondary', 'submit', false); ?>
                <p class="description">نتیجه درخواست در بالای صفحه و جزئیات آن در بخش لاگ‌ها نمایش داده می‌شود.</p>
            </form>
        </div>
        <?php
    }

    public function render_logs_page(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        global $wpdb;
        $table = self::table_name();
        $page = max(1, absint($_GET['paged'] ?? 1)); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $per_page = 50;
        $offset = ($page - 1) * $per_page;
        $status_filter = isset($_GET['route_status']) ? sanitize_key(wp_unslash($_GET['route_status'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

        $where = '';
        $params = array();
        if ('' !== $status_filter) {
            $where = ' WHERE route_status = %s';
            $params[] = $status_filter;
        }

        $count_sql = "SELECT COUNT(*) FROM {$table}{$where}"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $total = empty($params) ? (int) $wpdb->get_var($count_sql) : (int) $wpdb->get_var($wpdb->prepare($count_sql, $params)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

        $query = "SELECT * FROM {$table}{$where} ORDER BY id DESC LIMIT %d OFFSET %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $query_params = array_merge($params, array($per_page, $offset));
        $rows = $wpdb->get_results($wpdb->prepare($query, $query_params), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

        $labels = $this->route_labels();
        ?>
        <div class="wrap" dir="rtl">
            <h1>لاگ درخواست‌های HTTP</h1>
            <form method="get" style="margin: 12px 0;">
                <input type="hidden" name="page" value="spl-proxy-logs">
                <select name="route_status">
                    <option value="">همه مسیرها</option>
                    <?php foreach ($labels as $key => $label) : ?>
                        <option value="<?php echo esc_attr($key); ?>" <?php selected($status_filter, $key); ?>><?php echo esc_html($label); ?></option>
                    <?php endforeach; ?>
                </select>
                <?php submit_button('فیلتر', 'secondary', '', false); ?>
            </form>

            <table class="widefat striped fixed">
                <thead><tr><th style="width:145px">زمان UTC</th><th style="width:150px">مسیر</th><th style="width:90px">نتیجه</th><th style="width:70px">HTTP</th><th style="width:85px">مدت</th><th style="width:160px">دامنه</th><th>URL / خطا</th></tr></thead>
                <tbody>
                <?php if (empty($rows)) : ?>
                    <tr><td colspan="7">لاگی ثبت نشده است.</td></tr>
                <?php else : ?>
                    <?php foreach ($rows as $row) : ?>
                        <tr>
                            <td><?php echo esc_html($row['created_at']); ?></td>
                            <td><strong><?php echo esc_html($labels[$row['route_status']] ?? $row['route_status']); ?></strong><br><small><?php echo esc_html($row['transport']); ?></small></td>
                            <td><?php echo esc_html($row['result_status']); ?></td>
                            <td><?php echo esc_html($row['http_code'] ?: '—'); ?></td>
                            <td><?php echo esc_html($row['duration_ms']); ?> ms</td>
                            <td dir="ltr"><code><?php echo esc_html($row['host']); ?></code></td>
                            <td dir="ltr" style="word-break:break-all"><strong><?php echo esc_html($row['method']); ?></strong> <?php echo esc_html($row['url']); ?><?php if (!empty($row['error_message'])) : ?><br><span style="color:#b32d2e"><?php echo esc_html($row['error_message']); ?></span><?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>

            <?php
            $pages = max(1, (int) ceil($total / $per_page));
            echo wp_kses_post(paginate_links(array(
                'base'      => add_query_arg(array('page' => 'spl-proxy-logs', 'route_status' => $status_filter, 'paged' => '%#%'), admin_url('admin.php')),
                'format'    => '',
                'current'   => $page,
                'total'     => $pages,
                'prev_text' => 'قبلی',
                'next_text' => 'بعدی',
            )));
            ?>

            <hr>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" onsubmit="return confirm('تمام لاگ‌ها پاک شوند؟');">
                <?php wp_nonce_field('spl_proxy_clear_logs'); ?>
                <input type="hidden" name="action" value="spl_proxy_clear_logs">
                <?php submit_button('پاک کردن تمام لاگ‌ها', 'delete', 'submit', false); ?>
            </form>
        </div>
        <?php
    }

    public function handle_proxy_test(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('Access denied.');
        }
        check_admin_referer('spl_proxy_test');

        $url = isset($_POST['test_url']) ? esc_url_raw(wp_unslash($_POST['test_url'])) : '';
        if (!wp_http_validate_url($url)) {
            $this->redirect_with_notice('invalid_url');
        }

        $response = wp_remote_get($url, array(
            'timeout'     => 20,
            'redirection' => 3,
            'user-agent'  => 'Selective-Proxy-Logger/' . SPL_PROXY_VERSION . '; ' . home_url('/'),
        ));

        if (is_wp_error($response)) {
            set_transient('spl_proxy_test_error_' . get_current_user_id(), $response->get_error_message(), 60);
            $this->redirect_with_notice('test_failed');
        }

        set_transient('spl_proxy_test_code_' . get_current_user_id(), (int) wp_remote_retrieve_response_code($response), 60);
        $this->redirect_with_notice('test_success');
    }

    public function handle_clear_logs(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('Access denied.');
        }
        check_admin_referer('spl_proxy_clear_logs');

        global $wpdb;
        $wpdb->query('TRUNCATE TABLE ' . self::table_name()); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

        wp_safe_redirect(admin_url('admin.php?page=spl-proxy-logs'));
        exit;
    }

    private function redirect_with_notice(string $notice): void
    {
        wp_safe_redirect(add_query_arg(array('page' => 'spl-proxy', 'spl_notice' => $notice), admin_url('admin.php')));
        exit;
    }

    private function render_notice(string $notice): void
    {
        if ('test_success' === $notice) {
            $code = (int) get_transient('spl_proxy_test_code_' . get_current_user_id());
            delete_transient('spl_proxy_test_code_' . get_current_user_id());
            echo '<div class="notice notice-success is-dismissible"><p>درخواست تست انجام شد. کد HTTP: <strong>' . esc_html((string) $code) . '</strong>. جزئیات مسیر را در لاگ‌ها بررسی کنید.</p></div>';
        } elseif ('test_failed' === $notice) {
            $error = (string) get_transient('spl_proxy_test_error_' . get_current_user_id());
            delete_transient('spl_proxy_test_error_' . get_current_user_id());
            echo '<div class="notice notice-error is-dismissible"><p>درخواست تست ناموفق بود: ' . esc_html($error) . '</p></div>';
        } elseif ('invalid_url' === $notice) {
            echo '<div class="notice notice-error is-dismissible"><p>آدرس تست معتبر نیست.</p></div>';
        }
    }

    private function route_labels(): array
    {
        return array(
            'proxy_applied'         => 'پراکسی اعمال شد',
            'bypassed'              => 'اتصال مستقیم',
            'disabled'              => 'پراکسی غیرفعال',
            'matched_pending'       => 'در انتظار اعمال',
            'proxy_not_applied'     => 'پراکسی اعمال نشد',
            'invalid_configuration' => 'تنظیمات نامعتبر',
            'unknown'               => 'نامشخص',
        );
    }

    public function plugin_action_links(array $links): array
    {
        array_unshift($links, '<a href="' . esc_url(admin_url('admin.php?page=spl-proxy')) . '">تنظیمات</a>');
        return $links;
    }
}
