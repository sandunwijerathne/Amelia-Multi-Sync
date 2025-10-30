<?php
/**
 * Plugin Name: Amelia ⇄ Multi Sync
 * Description: Two-way integration between Amelia and MULTI (Setsails) with settings page, service mappings, webhook, and cron sync.
 * Version:     1.0.0
 * Author:      sandun / Encanto IT Solutions
 * Requires PHP: 7.4
 */

if (!defined('ABSPATH')) { exit; }

class Amelia_Multi_Sync {

    const OPTION_KEY     = 'ami_multi_settings';
    const CRON_HOOK      = 'ami_multi_sync_cron';
    const NONCE_ACTION   = 'ami_multi_settings_save';
    const LOG_FILE       = 'amelia-webhook.log'; // stored under wp-content/uploads/

    /** -----------------------------
     *  Boot
     * ------------------------------*/
    public static function init() {
        // Admin settings UI
        add_action('admin_menu', [__CLASS__, 'add_settings_page']);
        add_action('admin_init', [__CLASS__, 'register_settings']);

        // Webhook (Amelia → MULTI)
        add_action('rest_api_init', [__CLASS__, 'register_webhook_route']);

        // Cron: MULTI → Amelia
        add_action(self::CRON_HOOK, [__CLASS__, 'cron_pull_multi_and_push_amelia']);

        // Custom intervals (every 15 minutes)
        add_filter('cron_schedules', [__CLASS__, 'cron_schedules']);

        // Activation / Deactivation
        register_activation_hook(__FILE__, [__CLASS__, 'on_activate']);
        register_deactivation_hook(__FILE__, [__CLASS__, 'on_deactivate']);

        // Manual run from settings (nonce-protected)
        add_action('admin_post_ami_multi_run_now', [__CLASS__, 'handle_run_now']);
    }

    /** -----------------------------
     *  Settings
     * ------------------------------*/
    public static function default_settings() {
        return [
            'client_id'     => '',
            'client_secret' => '',
            'base_url'      => 'https://api.setsails.multi.software',
            'amelia_url'    => '',
            'amelia_key'    => '',
            'limit'         => 20, // pull last N reservations for cron
            // Mapping rows: [ ['service_name'=>'', 'service_id'=>'', 'excurs'=>''], ... ]
            'mappings'      => []
        ];
    }

    public static function get_settings() {
        $opts = get_option(self::OPTION_KEY, []);
        $defaults = self::default_settings();
        // Do not autoload secrets; ensure an array
        if (!is_array($opts)) $opts = [];
        $opts = array_merge($defaults, $opts);
        // Normalize mappings
        if (!is_array($opts['mappings'])) $opts['mappings'] = [];
        return $opts;
    }

    public static function register_settings() {
        register_setting(self::OPTION_KEY, self::OPTION_KEY, [
            'type' => 'array',
            'sanitize_callback' => [__CLASS__, 'sanitize_settings'],
            'default' => self::default_settings(),
            'show_in_rest' => false,
        ]);
    }

    public static function sanitize_settings($input) {
        $out = self::default_settings();

        $out['client_id']     = isset($input['client_id'])     ? sanitize_text_field($input['client_id']) : '';
        $out['client_secret'] = isset($input['client_secret']) ? sanitize_text_field($input['client_secret']) : '';
        $out['base_url']      = isset($input['base_url'])      ? esc_url_raw(rtrim($input['base_url'], '/')) : '';
        $out['amelia_url']    = isset($input['amelia_url'])    ? esc_url_raw($input['amelia_url']) : '';
        $out['amelia_key']    = isset($input['amelia_key'])    ? sanitize_text_field($input['amelia_key']) : '';
        $out['limit']         = isset($input['limit']) ? max(1, (int)$input['limit']) : 20;

        $out['mappings'] = [];
        if (!empty($input['mappings']) && is_array($input['mappings'])) {
            foreach ($input['mappings'] as $row) {
                $row_out = [
                    'service_name' => isset($row['service_name']) ? sanitize_text_field($row['service_name']) : '',
                    'service_id'   => isset($row['service_id'])   ? sanitize_text_field($row['service_id']) : '',
                    'excurs'       => isset($row['excurs'])       ? sanitize_text_field($row['excurs']) : '',
                ];
                if ($row_out['service_id'] !== '' || $row_out['excurs'] !== '' || $row_out['service_name'] !== '') {
                    $out['mappings'][] = $row_out;
                }
            }
        }

        // Ensure option isn't autoloaded (secrets!)
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->options} SET autoload='no' WHERE option_name=%s",
            self::OPTION_KEY
        ));

        return $out;
    }

    public static function add_settings_page() {
        add_options_page(
            'Amelia ⇄ Multi Sync',
            'Amelia ⇄ Multi Sync',
            'manage_options',
            'amelia-multi-sync',
            [__CLASS__, 'render_settings_page']
        );
    }

    public static function render_settings_page() {
        if (!current_user_can('manage_options')) return;
        $opts = self::get_settings();
        $action = esc_url(admin_url('options.php'));
        ?>
        <div class="wrap">
            <h1>Amelia ⇄ Multi Sync</h1>
            <form method="post" action="<?php echo $action; ?>">
                <?php settings_fields(self::OPTION_KEY); ?>
                <?php /* nonce inside settings_fields */ ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="client_id">MULTI Client ID</label></th>
                        <td><input type="text" name="<?php echo self::OPTION_KEY; ?>[client_id]" id="client_id" class="regular-text" value="<?php echo esc_attr($opts['client_id']); ?>" /></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="client_secret">MULTI Client Secret</label></th>
                        <td><input type="text" name="<?php echo self::OPTION_KEY; ?>[client_secret]" id="client_secret" class="regular-text" value="<?php echo esc_attr($opts['client_secret']); ?>" /></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="base_url">MULTI Base URL</label></th>
                        <td><input type="url" name="<?php echo self::OPTION_KEY; ?>[base_url]" id="base_url" class="regular-text" value="<?php echo esc_attr($opts['base_url']); ?>" placeholder="https://api.setsails.multi.software" /></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="amelia_url">Amelia API URL</label></th>
                        <td>
                            <input type="url" name="<?php echo self::OPTION_KEY; ?>[amelia_url]" id="amelia_url" class="regular-text" value="<?php echo esc_attr($opts['amelia_url']); ?>" placeholder="https://example.com/wp-admin/admin-ajax.php?action=wpamelia_api&call=/api/v1/bookings" />
                            <p class="description">Your site's Amelia API endpoint (admin-ajax + wpamelia_api &amp; call=/api/v1/bookings).</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="amelia_key">Amelia API Key</label></th>
                        <td><input type="text" name="<?php echo self::OPTION_KEY; ?>[amelia_key]" id="amelia_key" class="regular-text" value="<?php echo esc_attr($opts['amelia_key']); ?>" /></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="limit">Cron Fetch Limit</label></th>
                        <td><input type="number" min="1" step="1" name="<?php echo self::OPTION_KEY; ?>[limit]" id="limit" value="<?php echo (int)$opts['limit']; ?>" /></td>
                    </tr>
                </table>

                <h2>Service ↔ EXCURS Mapping</h2>
                <p>Use this to translate between Amelia <code>serviceId</code> and MULTI <code>EXCURS</code> codes.</p>

                <table class="widefat striped" id="ami-multi-mapping">
                    <thead>
                    <tr>
                        <th style="width:35%">Service Name (label)</th>
                        <th style="width:20%">Amelia Service ID</th>
                        <th style="width:30%">MULTI EXCURS</th>
                        <th style="width:15%"></th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (!empty($opts['mappings'])): ?>
                        <?php foreach ($opts['mappings'] as $i => $row): ?>
                            <tr>
                                <td><input type="text" name="<?php echo self::OPTION_KEY; ?>[mappings][<?php echo $i; ?>][service_name]" value="<?php echo esc_attr($row['service_name']); ?>" class="widefat" /></td>
                                <td><input type="text" name="<?php echo self::OPTION_KEY; ?>[mappings][<?php echo $i; ?>][service_id]"   value="<?php echo esc_attr($row['service_id']); ?>" class="widefat" /></td>
                                <td><input type="text" name="<?php echo self::OPTION_KEY; ?>[mappings][<?php echo $i; ?>][excurs]"       value="<?php echo esc_attr($row['excurs']); ?>" class="widefat" /></td>
                                <td><button type="button" class="button link-delete-row">Remove</button></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
                <p><button type="button" class="button" id="ami-multi-add-row">+ Add Mapping</button></p>

                <?php submit_button('Save Settings'); ?>
            </form>

            <hr>
            <h2>Sync Controls</h2>
            <p>Webhook (Amelia → Multi) endpoint is: <code><?php echo esc_html( home_url('/wp-json/ami/v1/booking-created') ); ?></code></p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field(self::NONCE_ACTION); ?>
                <input type="hidden" name="action" value="ami_multi_run_now" />
                <button type="submit" class="button button-primary">Run MULTI → Amelia sync now</button>
            </form>
        </div>

        <script>
        (function(){
            const tableBody = document.querySelector('#ami-multi-mapping tbody');
            document.getElementById('ami-multi-add-row').addEventListener('click', function(){
                const i = tableBody.querySelectorAll('tr').length;
                const tr = document.createElement('tr');
                tr.innerHTML =
                    '<td><input type="text" name="<?php echo self::OPTION_KEY; ?>[mappings]['+i+'][service_name]" class="widefat" /></td>'+
                    '<td><input type="text" name="<?php echo self::OPTION_KEY; ?>[mappings]['+i+'][service_id]" class="widefat" /></td>'+
                    '<td><input type="text" name="<?php echo self::OPTION_KEY; ?>[mappings]['+i+'][excurs]" class="widefat" /></td>'+
                    '<td><button type="button" class="button link-delete-row">Remove</button></td>';
                tableBody.appendChild(tr);
            });
            document.addEventListener('click', function(e){
                if (e.target && e.target.classList.contains('link-delete-row')) {
                    e.target.closest('tr').remove();
                }
            });
        })();
        </script>
        <?php
    }

    /** -----------------------------
     *  Webhook: Amelia → MULTI
     * ------------------------------*/
    public static function register_webhook_route() {
        register_rest_route('ami/v1','/booking-created',[
            'methods' => 'POST',
            'permission_callback' => '__return_true',
            'callback' => [__CLASS__, 'handle_amelia_webhook'],
        ]);
    }

    public static function handle_amelia_webhook(\WP_REST_Request $request) {
        $opts = self::get_settings();

        // Log raw body for diagnostics
        $body = $request->get_body();
        self::append_log($body);

        $data = json_decode($body, true);
        if (!$data) {
            error_log('[Amelia→MULTI] No/invalid JSON from webhook: ' . substr($body, 0, 500));
            return new \WP_REST_Response(['ok' => false, 'msg' => 'bad json'], 400);
        }

        $appointment = $data['appointment'] ?? [];
        $booking     = $appointment['bookings'][0] ?? [];
        $customer    = $booking['customer'] ?? [];
        $service_id  = $appointment['serviceId'] ?? ($appointment['service']['id'] ?? null);

        $date         = isset($appointment['bookingStart']) ? date('Y-m-d', strtotime($appointment['bookingStart'])) : '';
        $adults       = $booking['persons'] ?? 1;
        $total        = $booking['price'] ?? 0;
        $customerName = trim(($customer['firstName'] ?? '') . ' ' . ($customer['lastName'] ?? ''));
        $email        = $customer['email'] ?? '';
        $phone        = $customer['phone'] ?? '';

        // Find EXCURS by serviceId from saved mappings
        $excurs = '';
        foreach ($opts['mappings'] as $map) {
            if ((string)$map['service_id'] === (string)$service_id) {
                $excurs = $map['excurs'];
                break;
            }
        }

        $reservationData = [
            "EXCURSIONS" => [[
                "EXCURS"   => $excurs,
                "DATE"     => $date,
                "PICKUP"   => "dtpuwpzxgdppgutfjb",
                "ADULTS"   => (int)$adults,
                "TOUROP"   => "iankwobnhgdvbhuroq",
                "LANGUAGE" => "umkbwcaitmbbjgshxw",
                "TOTAL"    => (float)$total
            ]],
            "SALESMAN" => "rvveaikevfuclsjwjg",
            "NAME"     => $customerName,
            "WAYPAY"   => "vfirbofsxfidnkwivk",
            "EMAIL"    => $email,
            "PHONE"    => $phone,
            "REMARKS"  => "From Amelia",
            "CURRENCY" => "xyulhrjwroouspxgko"
        ];

        try {
            $api = new self\MultiAPI($opts['client_id'], $opts['client_secret'], $opts['base_url']);
            $resp = $api->makeReservation($reservationData);
            error_log('Amelia webhook reservation: ' . print_r($resp, true));
            return new \WP_REST_Response(['status' => 'ok', 'multi' => $resp], 200);
        } catch (\Exception $e) {
            error_log('[Amelia→MULTI] Exception: ' . $e->getMessage());
            return new \WP_REST_Response(['ok' => false, 'error' => $e->getMessage()], 500);
        }
    }

    /** -----------------------------
     *  Cron: MULTI → Amelia
     * ------------------------------*/
    public static function cron_schedules($schedules) {
        if (!isset($schedules['every_15_minutes'])) {
            $schedules['every_15_minutes'] = [
                'interval' => 15 * 60,
                'display'  => __('Every 15 Minutes'),
            ];
        }
        return $schedules;
    }

    public static function on_activate() {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + 60, 'every_15_minutes', self::CRON_HOOK);
        }
    }

    public static function on_deactivate() {
        $timestamp = wp_next_scheduled(self::CRON_HOOK);
        if ($timestamp) wp_unschedule_event($timestamp, self::CRON_HOOK);
    }

    public static function handle_run_now() {
        if (!current_user_can('manage_options')) wp_die('No perms');
        check_admin_referer(self::NONCE_ACTION);
        // Run immediately
        self::cron_pull_multi_and_push_amelia();
        wp_safe_redirect( admin_url('options-general.php?page=amelia-multi-sync&ran=1') );
        exit;
    }

    public static function cron_pull_multi_and_push_amelia() {
        $opts = self::get_settings();
        if (empty($opts['client_id']) || empty($opts['client_secret']) || empty($opts['base_url']) || empty($opts['amelia_url']) || empty($opts['amelia_key'])) {
            error_log('[MULTI→Amelia] Missing credentials/settings; aborting cron.');
            return;
        }

        try {
            $api = new self\MultiAPI($opts['client_id'], $opts['client_secret'], $opts['base_url']);
            $reservations = $api->getLatestReservations((int)$opts['limit']);

            foreach ($reservations as $res) {
                self::create_amelia_reservation($opts['amelia_url'], $opts['amelia_key'], $res, $opts['mappings']);
            }
        } catch (\Exception $e) {
            error_log('[MULTI→Amelia] Exception: ' . $e->getMessage());
        }
    }

    /** MULTI → Amelia: send one reservation */
    private static function create_amelia_reservation($amelia_url, $amelia_key, $reservation, $mappings) {
        $excursion = $reservation["Excursions"][0] ?? null;
        if (!$excursion) return;

        $customerName = explode(" ", $excursion["Name"] ?? "Guest Unknown");
        $firstName = $customerName[0] ?? "Guest";
        $lastName  = $customerName[1] ?? "";

        $email = $excursion["Email"] ?? "noemail@example.com";
        $phone = $excursion["Telephone"] ?? "";
        $bookingStart = date("Y-m-d H:i", strtotime($excursion["Date"] ?? "now"));
        $persons = (int)($excursion["Adults"] ?? 0) + (int)($excursion["Children"] ?? 0);

        // Reverse map: EXCURS → service_id
        $service_id = 1; // fallback
        $excurs_code = $excursion["Excurs"] ?? '';
        foreach ($mappings as $map) {
            if (!empty($map['excurs']) && (string)$map['excurs'] === (string)$excurs_code) {
                $service_id = (int)$map['service_id'];
                break;
            }
        }

        $data = [
            "type" => "appointment",
            "bookings" => [[
                "extras"    => [],
                "deposit"   => true,
                "locale"    => "en_US",
                "persons"   => max(1, (int)$persons),
                "customerId"=> null,
                "customer"  => [
                    "id"        => null,
                    "firstName" => $firstName,
                    "lastName"  => $lastName,
                    "email"     => $email,
                    "phone"     => $phone,
                    "countryPhoneIso" => "LK",
                ],
                "duration"  => 1800
            ]],
            "payment" => [
                "gateway" => "onSite",
                "currency"=> "EUR",
                "data"    => new stdClass()
            ],
            "bookingStart"        => $bookingStart,
            "notifyParticipants"  => 1,
            "locationId"          => 1,
            "providerId"          => 1,
            "serviceId"           => $service_id
        ];

        $headers = [
            "Content-Type: application/json",
            "Amelia: " . $amelia_key
        ];

        $ch = curl_init($amelia_url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);

        $response = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($err) {
            error_log('[MULTI→Amelia] cURL Error: ' . $err);
            return;
        }

        if ($http_code != 200 && $http_code != 201) {
            error_log('[MULTI→Amelia] Error response (' . $http_code . '): ' . $response);
        } else {
            error_log('[MULTI→Amelia] Success: ' . $response);
        }
    }

    /** -----------------------------
     *  Helpers
     * ------------------------------*/
    private static function uploads_dir() {
        $upload_dir = wp_upload_dir(null, false);
        if (!empty($upload_dir['basedir'])) {
            return trailingslashit($upload_dir['basedir']);
        }
        return WP_CONTENT_DIR . '/uploads/';
    }

    private static function append_log($line) {
        $file = self::uploads_dir() . self::LOG_FILE;
        @file_put_contents($file, date('c') . " " . $line . PHP_EOL, FILE_APPEND);
    }

    /** -----------------------------
     *  Embedded Multi API Client
     * ------------------------------*/
    namespace self; // isolate the client class within the plugin file

    class MultiAPI {
        private $client_id;
        private $client_secret;
        private $base_url;
        private $access_token;

        public function __construct($client_id, $client_secret, $base_url) {
            if (!$client_id || !$client_secret || !$base_url) {
                throw new \Exception('Missing MULTI credentials/base URL');
            }
            $this->client_id = $client_id;
            $this->client_secret = $client_secret;
            $this->base_url = rtrim($base_url, "/");
            $this->authenticate();
        }

        private function authenticate() {
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $this->base_url . "/oauth");
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                "Content-Type: application/x-www-form-urlencoded"
            ]);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query([
                "grant_type"    => "client_credentials",
                "scope"         => "pull-channel",
                "client_id"     => $this->client_id,
                "client_secret" => $this->client_secret
            ]));
            curl_setopt($ch, CURLOPT_TIMEOUT, 25);

            $response = curl_exec($ch);
            if (curl_errno($ch)) {
                $err = curl_error($ch);
                curl_close($ch);
                throw new \Exception("Auth cURL Error: " . $err);
            }
            curl_close($ch);

            $data = json_decode($response, true);
            if (!isset($data["access_token"])) {
                throw new \Exception("Error getting token: " . $response);
            }
            $this->access_token = $data["access_token"];
        }

        public function makeReservation($reservationData) {
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $this->base_url . "/13");
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                "Authorization: Bearer " . $this->access_token,
                "Content-Type: application/json"
            ]);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($reservationData));
            curl_setopt($ch, CURLOPT_TIMEOUT, 30);

            $response = curl_exec($ch);
            if (curl_errno($ch)) {
                $err = curl_error($ch);
                curl_close($ch);
                throw new \Exception("cURL Error: " . $err);
            }

            $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            $decoded = json_decode($response, true);
            if ($http_code < 200 || $http_code >= 300) {
                throw new \Exception("HTTP $http_code: " . $response);
            }
            return $decoded ?: $response;
        }

        public function getLatestReservations($limit = 10) {
            $url = $this->base_url . "/11";

            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                "Authorization: Bearer " . $this->access_token,
                "Content-Type: application/x-www-form-urlencoded"
            ]);
            curl_setopt($ch, CURLOPT_TIMEOUT, 30);

            $response = curl_exec($ch);
            if (curl_errno($ch)) {
                $err = curl_error($ch);
                curl_close($ch);
                throw new \Exception("cURL Error: " . $err);
            }
            $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($http_code !== 200) {
                throw new \Exception("HTTP Error: $http_code | Response: $response");
            }

            $data = json_decode($response, true);
            if (!is_array($data)) {
                throw new \Exception("Invalid JSON: " . $response);
            }

            // Sort newest first by first excursion Date
            usort($data, function($a, $b) {
                $aDate = strtotime($a["Excursions"][0]["Date"] ?? 0);
                $bDate = strtotime($b["Excursions"][0]["Date"] ?? 0);
                return $bDate - $aDate;
            });

            return array_slice($data, 0, $limit);
        }
    }
}

// Bootstrap
Amelia_Multi_Sync::init();
