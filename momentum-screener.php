<?php
/**
 * Plugin Name: Momentum Monthly для российских акций
 * Plugin URI: https://github.com/momentum-screener
 * Description: Месячный скринер моментума для российского рынка акций с бэктестингом и рекомендациями
 * Version: 1.3.0
 * Author: Momentum Screener Team
 * Author URI: https://github.com/momentum-screener
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: momentum-month
 * Domain Path: /languages
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

// Define plugin constants
define('MOMENTUM_MONTH_VERSION', '1.3.0');
define('MOMENTUM_MONTH_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('MOMENTUM_MONTH_PLUGIN_URL', plugin_dir_url(__FILE__));

/**
 * Main Plugin Class
 */
class Momentum_Month {

    private static $instance = null;

    /**
     * Get singleton instance
     */
    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Constructor
     */
    private function __construct() {
        $this->init_hooks();
    }

    /**
     * Initialize hooks
     */
    private function init_hooks() {
        // Allow XLSX uploads
        add_filter('upload_mimes', array($this, 'allow_xlsx_upload'));
        add_filter('wp_check_filetype_and_ext', array($this, 'fix_xlsx_upload'), 10, 5);

        // Admin hooks
        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('admin_init', array($this, 'register_settings'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_scripts'));

        // Frontend hooks
        add_action('wp_enqueue_scripts', array($this, 'enqueue_frontend_scripts'));
        add_shortcode('momentum_monthly', array($this, 'render_shortcode'));

        // AJAX hooks
        add_action('wp_ajax_momentum_month_get_file_url', array($this, 'ajax_get_file_url'));
        add_action('wp_ajax_nopriv_momentum_month_get_file_url', array($this, 'ajax_get_file_url'));

        // New: serve pre-parsed JSON data (no SheetJS in browser)
        add_action('wp_ajax_momentum_month_get_data', array($this, 'ajax_get_data'));
        add_action('wp_ajax_nopriv_momentum_month_get_data', array($this, 'ajax_get_data'));

        // Clear parsed-data cache when admin saves a new Excel file
        add_action('update_option_momentum_month_settings', array($this, 'clear_data_cache'));
    }

    /**
     * Allow XLSX file uploads
     */
    public function allow_xlsx_upload($mimes) {
        $mimes['xlsx'] = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
        $mimes['xls'] = 'application/vnd.ms-excel';
        return $mimes;
    }

    /**
     * Fix XLSX upload check
     */
    public function fix_xlsx_upload($data, $file, $filename, $mimes, $real_mime = '') {
        if (!empty($data['ext']) && !empty($data['type'])) {
            return $data;
        }

        $filetype = wp_check_filetype($filename, $mimes);

        if ('xlsx' === $filetype['ext']) {
            $data['ext'] = 'xlsx';
            $data['type'] = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
        } elseif ('xls' === $filetype['ext']) {
            $data['ext'] = 'xls';
            $data['type'] = 'application/vnd.ms-excel';
        }

        return $data;
    }

    /**
     * Add admin menu
     */
    public function add_admin_menu() {
        add_options_page(
            __('Momentum Month', 'momentum-month'),
            __('Momentum Month', 'momentum-month'),
            'manage_options',
            'momentum-month',
            array($this, 'render_admin_page')
        );
    }

    /**
     * Register settings
     */
    public function register_settings() {
        register_setting('momentum_month_options', 'momentum_month_settings', array(
            'sanitize_callback' => array($this, 'sanitize_settings')
        ));

        add_settings_section(
            'momentum_month_main',
            __('Настройки источника данных', 'momentum-month'),
            array($this, 'settings_section_callback'),
            'momentum-month'
        );

        add_settings_field(
            'excel_file_id',
            __('Excel файл с данными', 'momentum-month'),
            array($this, 'excel_file_callback'),
            'momentum-month',
            'momentum_month_main'
        );

        add_settings_field(
            'default_lookback',
            __('Период расчета по умолчанию (мес)', 'momentum-month'),
            array($this, 'default_lookback_callback'),
            'momentum-month',
            'momentum_month_main'
        );

        add_settings_field(
            'default_holding',
            __('Период удержания по умолчанию (мес)', 'momentum-month'),
            array($this, 'default_holding_callback'),
            'momentum-month',
            'momentum_month_main'
        );

        add_settings_field(
            'default_topn',
            __('Количество акций по умолчанию', 'momentum-month'),
            array($this, 'default_topn_callback'),
            'momentum-month',
            'momentum_month_main'
        );
    }

    /**
     * Sanitize settings
     */
    public function sanitize_settings($input) {
        $sanitized = array();

        if (isset($input['excel_file_id'])) {
            $sanitized['excel_file_id'] = absint($input['excel_file_id']);
        }

        if (isset($input['default_lookback'])) {
            $sanitized['default_lookback'] = min(24, max(1, absint($input['default_lookback'])));
        }

        if (isset($input['default_holding'])) {
            $sanitized['default_holding'] = min(6, max(1, absint($input['default_holding'])));
        }

        if (isset($input['default_topn'])) {
            $sanitized['default_topn'] = min(30, max(5, absint($input['default_topn'])));
        }

        return $sanitized;
    }

    /**
     * Settings section callback
     */
    public function settings_section_callback() {
        echo '<p>' . esc_html__('Загрузите Excel файл с ценами акций через медиа-библиотеку WordPress.', 'momentum-month') . '</p>';
    }

    /**
     * Excel file field callback
     */
    public function excel_file_callback() {
        $options = get_option('momentum_month_settings');
        $file_id = isset($options['excel_file_id']) ? $options['excel_file_id'] : '';
        $file_url = $file_id ? wp_get_attachment_url($file_id) : '';
        $file_name = $file_id ? basename(get_attached_file($file_id)) : '';

        ?>
        <div class="ms-file-upload">
            <input type="hidden" name="momentum_month_settings[excel_file_id]" id="excel_file_id" value="<?php echo esc_attr($file_id); ?>" />
            <input type="text" id="excel_file_name" value="<?php echo esc_attr($file_name); ?>" class="regular-text" readonly />
            <button type="button" class="button ms-upload-btn" data-target="excel_file_id" data-name="excel_file_name">
                <?php esc_html_e('Выбрать файл', 'momentum-month'); ?>
            </button>
            <button type="button" class="button ms-remove-btn" data-target="excel_file_id" data-name="excel_file_name" <?php echo empty($file_id) ? 'style="display:none;"' : ''; ?>>
                <?php esc_html_e('Удалить', 'momentum-month'); ?>
            </button>
        </div>
        <p class="description"><?php esc_html_e('Файл должен содержать лист "цены". Опционально: лист "дивиденды" (или "Дивид") и лист "хедж" (цена фьючерса на индекс)', 'momentum-month'); ?></p>
        <?php
    }

    /**
     * Default lookback field callback
     */
    public function default_lookback_callback() {
        $options = get_option('momentum_month_settings');
        $value = isset($options['default_lookback']) ? $options['default_lookback'] : 6;
        echo '<input type="number" name="momentum_month_settings[default_lookback]" value="' . esc_attr($value) . '" min="1" max="24" class="small-text" />';
    }

    /**
     * Default holding field callback
     */
    public function default_holding_callback() {
        $options = get_option('momentum_month_settings');
        $value = isset($options['default_holding']) ? $options['default_holding'] : 1;
        echo '<input type="number" name="momentum_month_settings[default_holding]" value="' . esc_attr($value) . '" min="1" max="6" class="small-text" />';
    }

    /**
     * Default topN field callback
     */
    public function default_topn_callback() {
        $options = get_option('momentum_month_settings');
        $value = isset($options['default_topn']) ? $options['default_topn'] : 10;
        echo '<input type="number" name="momentum_month_settings[default_topn]" value="' . esc_attr($value) . '" min="5" max="30" class="small-text" />';
    }

    /**
     * Render admin page
     */
    public function render_admin_page() {
        if (!current_user_can('manage_options')) {
            return;
        }
        ?>
        <div class="wrap">
            <h1><?php echo esc_html(get_admin_page_title()); ?></h1>

            <form action="options.php" method="post">
                <?php
                settings_fields('momentum_month_options');
                do_settings_sections('momentum-month');
                submit_button(__('Сохранить настройки', 'momentum-month'));
                ?>
            </form>

            <hr>

            <h2><?php esc_html_e('Использование', 'momentum-month'); ?></h2>
            <p><?php esc_html_e('Используйте шорткод на любой странице:', 'momentum-month'); ?></p>
            <code>[momentum_monthly]</code>

            <h3><?php esc_html_e('Параметры шорткода:', 'momentum-month'); ?></h3>
            <ul>
                <li><code>lookback="6"</code> — <?php esc_html_e('Период расчета momentum (1-24 мес)', 'momentum-month'); ?></li>
                <li><code>holding="1"</code> — <?php esc_html_e('Период удержания (1-6 мес)', 'momentum-month'); ?></li>
                <li><code>topn="10"</code> — <?php esc_html_e('Количество акций в портфеле (5-30)', 'momentum-month'); ?></li>
                <li><code>dividends="1"</code> — <?php esc_html_e('Учёт дивидендов по умолчанию (1 — вкл, 0 — выкл)', 'momentum-month'); ?></li>
                <li><code>skip="1"</code> — <?php esc_html_e('Фильтр последнего месяца (Reversal Effect) по умолчанию (1 — вкл, 0 — выкл)', 'momentum-month'); ?></li>
                <li><code>volfilter="1"</code> — <?php esc_html_e('Фильтр волатильности включён по умолчанию (1 — вкл, 0 — выкл)', 'momentum-month'); ?></li>
                <li><code>maxvol="50"</code> — <?php esc_html_e('Порог макс. волатильности по умолчанию, % (20-100)', 'momentum-month'); ?></li>
                <li><code>riskadj="1"</code> — <?php esc_html_e('Риск-корректированный momentum по умолчанию (1 — вкл, 0 — выкл)', 'momentum-month'); ?></li>
                <li><code>returnfilter="1"</code> — <?php esc_html_e('Фильтр границ доходности включён по умолчанию (1 — вкл, 0 — выкл)', 'momentum-month'); ?></li>
                <li><code>minreturn="30"</code> — <?php esc_html_e('Нижняя граница доходности по умолчанию, % (от -50 до 100)', 'momentum-month'); ?></li>
                <li><code>maxreturn="160"</code> — <?php esc_html_e('Верхняя граница доходности по умолчанию, % (50-300)', 'momentum-month'); ?></li>
                <li><code>hedge="1"</code> — <?php esc_html_e('Хедж (шорт фьючерса на индекс) включён по умолчанию (1 — вкл, 0 — выкл). Требует лист "хедж" в Excel', 'momentum-month'); ?></li>
                <li><code>hedgepct="100"</code> — <?php esc_html_e('Доля капитала в шорте по умолчанию, % (50-100)', 'momentum-month'); ?></li>
                <li><code>tickers="SBER,GAZP,LKOH"</code> — <?php esc_html_e('Ограничить расчёт только указанными тикерами (через запятую). Если не указан — используются все тикеры из файла.', 'momentum-month'); ?></li>
            </ul>
            <p><?php esc_html_e('Все атрибуты задают только начальные значения — пользователь может их менять, если параметр не заблокирован. Пример «предустановленной» конфигурации:', 'momentum-month'); ?></p>
            <code>[momentum_monthly lookback="12" topn="15" volfilter="1" maxvol="40" returnfilter="1" minreturn="30" maxreturn="160"]</code>
            <p><?php esc_html_e('Атрибут tickers позволяет размещать несколько скринеров на разных страницах с разными наборами акций:', 'momentum-month'); ?></p>
            <code>[momentum_monthly tickers="SBER,GAZP,LKOH,YNDX,GMKN"]</code>

            <h3><?php esc_html_e('Блокировка фильтров:', 'momentum-month'); ?></h3>
            <p><?php esc_html_e('Добавьте атрибуты lock_*="1", чтобы запретить пользователю изменять соответствующий параметр. Пример:', 'momentum-month'); ?></p>
            <code>[momentum_monthly lookback="12" holding="1" topn="15" lock_lookback="1" lock_holding="1"]</code>
            <table class="widefat striped" style="margin-top:12px; max-width:700px;">
                <thead>
                    <tr>
                        <th><?php esc_html_e('Атрибут', 'momentum-month'); ?></th>
                        <th><?php esc_html_e('Что блокирует', 'momentum-month'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <tr><td><code>lock_lookback="1"</code></td><td><?php esc_html_e('Период расчёта momentum', 'momentum-month'); ?></td></tr>
                    <tr><td><code>lock_holding="1"</code></td><td><?php esc_html_e('Период удержания', 'momentum-month'); ?></td></tr>
                    <tr><td><code>lock_topn="1"</code></td><td><?php esc_html_e('Количество акций в портфеле', 'momentum-month'); ?></td></tr>
                    <tr><td><code>lock_dividends="1"</code></td><td><?php esc_html_e('Тогл учёта дивидендов', 'momentum-month'); ?></td></tr>
                    <tr><td><code>lock_skip="1"</code></td><td><?php esc_html_e('Слайдер Reversal Effect (пропуск N последних месяцев)', 'momentum-month'); ?></td></tr>
                    <tr><td><code>lock_vol="1"</code></td><td><?php esc_html_e('Фильтр волатильности (тогл + слайдер)', 'momentum-month'); ?></td></tr>
                    <tr><td><code>lock_riskadj="1"</code></td><td><?php esc_html_e('Риск-корректированный momentum', 'momentum-month'); ?></td></tr>
                    <tr><td><code>lock_return="1"</code></td><td><?php esc_html_e('Фильтр границ доходности (тогл + слайдеры)', 'momentum-month'); ?></td></tr>
                    <tr><td><code>lock_hedge="1"</code></td><td><?php esc_html_e('Хедж (тогл + слайдер доли капитала)', 'momentum-month'); ?></td></tr>
                </tbody>
            </table>

            <hr>

            <h2><?php esc_html_e('Требования к Excel файлу', 'momentum-month'); ?></h2>
            <ul>
                <li><?php esc_html_e('Формат: .xlsx', 'momentum-month'); ?></li>
                <li><?php esc_html_e('Лист с названием "цены"', 'momentum-month'); ?></li>
                <li><?php esc_html_e('Первый столбец: Time (даты)', 'momentum-month'); ?></li>
                <li><?php esc_html_e('Остальные столбцы: тикеры акций с ценами', 'momentum-month'); ?></li>
                <li><?php esc_html_e('Опционально: лист "дивиденды" или "Дивид" с дивидендами', 'momentum-month'); ?></li>
                <li><?php esc_html_e('Опционально: лист "хедж" — первый столбец Time (даты как в "цены"), второй столбец — помесячная цена фьючерса на индекс', 'momentum-month'); ?></li>
            </ul>
        </div>
        <?php
    }

    /**
     * Enqueue admin scripts
     */
    public function enqueue_admin_scripts($hook) {
        if ('settings_page_momentum-month' !== $hook) {
            return;
        }

        wp_enqueue_media();

        wp_enqueue_style(
            'momentum-month-admin',
            MOMENTUM_MONTH_PLUGIN_URL . 'assets/css/admin.css',
            array(),
            MOMENTUM_MONTH_VERSION
        );

        wp_enqueue_script(
            'momentum-month-admin',
            MOMENTUM_MONTH_PLUGIN_URL . 'assets/js/admin.js',
            array('jquery'),
            MOMENTUM_MONTH_VERSION,
            true
        );
    }

    /**
     * Enqueue frontend scripts
     */
    public function enqueue_frontend_scripts() {
        global $post;
        if (!is_a($post, 'WP_Post') || !has_shortcode($post->post_content, 'momentum_monthly')) {
            return;
        }

        // React/htm/Chart.js — те же handles что у momentum-week,
        // WordPress загрузит их один раз если оба плагина активны
        wp_enqueue_script('chartjs',
            'https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js',
            [], '4.4.1', true);
        wp_enqueue_script('mw-react',
            'https://cdn.jsdelivr.net/npm/react@18/umd/react.production.min.js',
            [], '18', true);
        wp_enqueue_script('mw-react-dom',
            'https://cdn.jsdelivr.net/npm/react-dom@18/umd/react-dom.production.min.js',
            ['mw-react'], '18', true);
        wp_enqueue_script('mw-htm',
            'https://cdn.jsdelivr.net/npm/htm@3.1.1/dist/htm.umd.js',
            [], '3.1.1', true);

        wp_enqueue_style('momentum-month',
            MOMENTUM_MONTH_PLUGIN_URL . 'assets/css/momentum-screener.css',
            [], MOMENTUM_MONTH_VERSION);

        // Handle скрипта уникальный — momentum-month, не momentum-week
        wp_enqueue_script('momentum-month',
            MOMENTUM_MONTH_PLUGIN_URL . 'assets/js/momentum-app.js',
            ['mw-react', 'mw-react-dom', 'mw-htm', 'chartjs'],
            MOMENTUM_MONTH_VERSION, true);

        $options   = get_option('momentum_month_settings');
        $file_id   = isset($options['excel_file_id']) ? absint($options['excel_file_id']) : 0;
        $file_path = $file_id ? get_attached_file($file_id) : '';
        if ($file_path && file_exists($file_path)) {
            $cache_key = 'mm_data_' . md5($file_path . filemtime($file_path));
            $data = get_transient($cache_key);
            if ($data === false) {
                $data = momentum_month_parse_excel($file_path);
                if (!is_wp_error($data)) set_transient($cache_key, $data, WEEK_IN_SECONDS);
            }
            if (!is_wp_error($data) && !empty($data['prices'])) {
                wp_add_inline_script('momentum-month',
                    'window.__momentumData__=' . wp_json_encode($data) . ';', 'before');
            }
        }
    }

    /**
     * Render shortcode
     */
    public function render_shortcode($atts) {
        $options = get_option('momentum_month_settings');

        $atts = shortcode_atts(array(
            'lookback' => isset($options['default_lookback']) ? $options['default_lookback'] : 6,
            'holding' => isset($options['default_holding']) ? $options['default_holding'] : 1,
            'topn' => isset($options['default_topn']) ? $options['default_topn'] : 10,
            // Default values for the remaining controls (toggles + filter percentages).
            // Empty string means "use the built-in default" (handled in JS).
            'dividends'    => '',
            'skip'         => '',
            'volfilter'    => '',
            'maxvol'       => '',
            'riskadj'      => '',
            'returnfilter' => '',
            'minreturn'    => '',
            'maxreturn'    => '',
            'hedge'        => '',
            'hedgepct'     => '',
            'lock_lookback' => '0',
            'lock_holding' => '0',
            'lock_topn' => '0',
            'lock_dividends' => '0',
            'lock_skip' => '0',
            'lock_vol' => '0',
            'lock_riskadj' => '0',
            'lock_return' => '0',
            'lock_hedge' => '0',
            'tickers' => '',
        ), $atts);

        ob_start();
        include MOMENTUM_MONTH_PLUGIN_DIR . 'includes/shortcode-template.php';
        return ob_get_clean();
    }

    /**
     * AJAX handler for getting file URL (legacy, kept for compatibility)
     */
    public function ajax_get_file_url() {
        $options = get_option('momentum_month_settings');

        $excel_url = '';
        if (!empty($options['excel_file_id'])) {
            $excel_url = wp_get_attachment_url($options['excel_file_id']);
        }

        wp_send_json_success(array(
            'excelUrl' => $excel_url
        ));
    }

    /**
     * AJAX handler: return pre-parsed Excel data as JSON (cached).
     * No SheetJS needed in the browser — PHP does the parsing once.
     */
    public function ajax_get_data() {
        check_ajax_referer('momentum_month_data', 'nonce');

        $options = get_option('momentum_month_settings');

        if (empty($options['excel_file_id'])) {
            wp_send_json_error(array('message' => __('Excel файл не настроен. Перейдите в Настройки > Momentum Month', 'momentum-month')));
            return;
        }

        $file_path = get_attached_file($options['excel_file_id']);

        if (!$file_path || !file_exists($file_path)) {
            wp_send_json_error(array('message' => __('Excel файл не найден на сервере', 'momentum-month')));
            return;
        }

        // Cache key changes automatically when the file is modified
        $cache_key = 'mm_data_' . md5($file_path . filemtime($file_path));
        $cached    = get_transient($cache_key);

        if ($cached !== false) {
            wp_send_json_success($cached);
            return;
        }

        $data = momentum_month_parse_excel($file_path);

        if (is_wp_error($data)) {
            wp_send_json_error(array('message' => $data->get_error_message()));
            return;
        }

        // Cache for one week (auto-invalidated when file mtime changes)
        set_transient($cache_key, $data, WEEK_IN_SECONDS);

        wp_send_json_success($data);
    }

    /**
     * Wipe all cached parsed-data transients when settings are saved.
     */
    public function clear_data_cache() {
        global $wpdb;
        $wpdb->query(
            "DELETE FROM {$wpdb->options}
             WHERE option_name LIKE '_transient_mm_data_%'
                OR option_name LIKE '_transient_timeout_mm_data_%'"
        );
    }
}

// Initialize plugin
function momentum_month_init() {
    return Momentum_Month::get_instance();
}
add_action('plugins_loaded', 'momentum_month_init');

// Activation hook
register_activation_hook(__FILE__, 'momentum_month_activate');
function momentum_month_activate() {
    // Set default options
    $defaults = array(
        'excel_file_id' => '',
        'default_lookback' => 6,
        'default_holding' => 1,
        'default_topn' => 10,
    );

    add_option('momentum_month_settings', $defaults);
}

// Deactivation hook
register_deactivation_hook(__FILE__, 'momentum_month_deactivate');
function momentum_month_deactivate() {
    // Nothing to clean up
}

// ─────────────────────────────────────────────────────────────────────────────
// PHP xlsx parser — no external dependencies (uses ZipArchive + DOMDocument)
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Parse an .xlsx file and return price + dividend data as plain PHP arrays.
 *
 * Returns array( 'prices' => [...], 'dividends' => [...] | null, 'hedge' => [...] | null )
 * or WP_Error on failure.
 *
 * Each element of 'prices' / 'dividends' is an associative array:
 *   [ 'Time' => <Excel serial number as float>, 'TICKER' => <price as float|null>, ... ]
 *
 * The JavaScript side already knows how to convert Excel serial dates via
 * parseExcelDate(), so we intentionally leave dates as serial numbers.
 */
function momentum_month_parse_excel($file_path) {
    if (!class_exists('ZipArchive')) {
        return new WP_Error('no_zip', 'PHP ZipArchive extension is not available');
    }

    $zip = new ZipArchive();
    if ($zip->open($file_path) !== true) {
        return new WP_Error('open_failed', 'Cannot open Excel file: ' . basename($file_path));
    }

    try {
        $shared = _mm_xlsx_shared_strings($zip);
        $sheets = _mm_xlsx_sheet_map($zip);

        // Find the price sheet
        $price_sheet = null;
        foreach (array('цены', 'Цены', 'prices', 'Prices') as $name) {
            if (isset($sheets[$name])) { $price_sheet = $sheets[$name]; break; }
        }
        if (!$price_sheet) {
            $zip->close();
            return new WP_Error('no_price_sheet',
                'Sheet "цены" not found. Available sheets: ' . implode(', ', array_keys($sheets)));
        }

        $prices = _mm_xlsx_parse_sheet($zip, $price_sheet, $shared);
        if (empty($prices)) {
            $zip->close();
            return new WP_Error('empty_sheet', 'Price sheet "цены" is empty');
        }

        // Find dividend sheet (optional)
        $div_data = null;
        foreach (array('Дивид', 'дивиденды', 'Дивиденды', 'dividends', 'Dividends') as $name) {
            if (isset($sheets[$name])) {
                $div_data = _mm_xlsx_parse_sheet($zip, $sheets[$name], $shared);
                break;
            }
        }

        // Find hedge sheet (optional): a single index-futures price series,
        // aligned by row to the price rows. First column is Time; the first
        // non-Time column is used as the futures price.
        $hedge_data = null;
        foreach (array('хедж', 'Хедж', 'hedge', 'Hedge', 'фьючерс', 'Фьючерс') as $name) {
            if (isset($sheets[$name])) {
                $hedge_data = _mm_xlsx_parse_sheet($zip, $sheets[$name], $shared);
                break;
            }
        }

        $zip->close();

        return array(
            'prices'    => $prices,
            'dividends' => $div_data,
            'hedge'     => $hedge_data,
        );

    } catch (Exception $e) {
        $zip->close();
        return new WP_Error('parse_error', $e->getMessage());
    }
}

/**
 * Parse xl/sharedStrings.xml → indexed array of strings.
 */
function _mm_xlsx_shared_strings($zip) {
    $strings = array();
    $xml_str = $zip->getFromName('xl/sharedStrings.xml');
    if (!$xml_str) return $strings;

    $dom = new DOMDocument();
    if (!@$dom->loadXML($xml_str)) return $strings;

    foreach ($dom->getElementsByTagName('si') as $si) {
        // Rich text: concatenate all <t> descendants
        $text  = '';
        $t_els = $si->getElementsByTagName('t');
        foreach ($t_els as $t) {
            $text .= $t->textContent;
        }
        $strings[] = $text;
    }

    return $strings;
}

/**
 * Parse xl/workbook.xml + xl/_rels/workbook.xml.rels
 * → associative array [ sheet_name => 'xl/worksheets/sheet1.xml', ... ]
 */
function _mm_xlsx_sheet_map($zip) {
    $map = array();

    $wb_str = $zip->getFromName('xl/workbook.xml');
    if (!$wb_str) return $map;

    $rels_str = $zip->getFromName('xl/_rels/workbook.xml.rels');
    $rels     = array();
    if ($rels_str) {
        $rdom = new DOMDocument();
        if (@$rdom->loadXML($rels_str)) {
            foreach ($rdom->getElementsByTagName('Relationship') as $rel) {
                $rels[$rel->getAttribute('Id')] = $rel->getAttribute('Target');
            }
        }
    }

    $wdom = new DOMDocument();
    if (!@$wdom->loadXML($wb_str)) return $map;

    foreach ($wdom->getElementsByTagName('sheet') as $sheet) {
        $name = $sheet->getAttribute('name');
        // r:id attribute lives in the r namespace
        $rid  = $sheet->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
        if (!$rid) $rid = $sheet->getAttribute('r:id');

        if ($rid && isset($rels[$rid])) {
            $target = $rels[$rid];
            // Targets are relative to xl/, e.g. "worksheets/sheet1.xml"
            if (strpos($target, '/') !== 0 && strpos($target, 'xl/') !== 0) {
                $target = 'xl/' . $target;
            }
            $map[$name] = $target;
        }
    }

    return $map;
}

/**
 * Parse a single worksheet XML file → array of row objects (associative arrays).
 * First row is treated as the header row.
 *
 * Numbers are returned as PHP floats; strings as PHP strings; missing cells as null.
 */
function _mm_xlsx_parse_sheet($zip, $path, $shared_strings) {
    $xml_str = $zip->getFromName($path);
    if (!$xml_str) return array();

    $dom = new DOMDocument();
    if (!@$dom->loadXML($xml_str)) return array();

    $headers  = null; // [ col_index => header_name ]
    $rows_out = array();

    foreach ($dom->getElementsByTagName('row') as $row_el) {
        $row_values = array(); // col_index => value
        $max_col    = 0;

        foreach ($row_el->getElementsByTagName('c') as $cell) {
            $ref  = $cell->getAttribute('r');       // e.g. "A1", "BC42"
            $type = $cell->getAttribute('t');       // "s", "str", "b", "inlineStr", ""

            // Resolve column index (0-based) from the cell reference
            $col = _mm_xlsx_col_index($ref);
            if ($col > $max_col) $max_col = $col;

            // Cell value
            $v_els = $cell->getElementsByTagName('v');
            $val_str = ($v_els->length > 0) ? $v_els->item(0)->textContent : null;

            if ($val_str === null || $val_str === '') {
                // Check for inline string
                $is_els = $cell->getElementsByTagName('is');
                if ($is_els->length > 0) {
                    $t_els = $is_els->item(0)->getElementsByTagName('t');
                    $val_str = ($t_els->length > 0) ? $t_els->item(0)->textContent : null;
                    $type = 'str';
                }
            }

            if ($val_str === null) {
                $row_values[$col] = null;
                continue;
            }

            switch ($type) {
                case 's': // shared string index
                    $idx = (int) $val_str;
                    $row_values[$col] = isset($shared_strings[$idx]) ? $shared_strings[$idx] : '';
                    break;
                case 'b': // boolean
                    $row_values[$col] = (bool)(int)$val_str;
                    break;
                case 'str':
                case 'inlineStr':
                    $row_values[$col] = $val_str;
                    break;
                default: // number (prices, dates stored as Excel serials)
                    $row_values[$col] = is_numeric($val_str) ? (float)$val_str : $val_str;
            }
        }

        if ($headers === null) {
            // First row → build header map
            $headers = array();
            for ($i = 0; $i <= $max_col; $i++) {
                $headers[$i] = isset($row_values[$i]) ? (string)$row_values[$i] : '';
            }
        } else {
            // Data row → build associative array
            $obj = array();
            foreach ($headers as $col => $name) {
                if ($name === '') continue;
                $obj[$name] = isset($row_values[$col]) ? $row_values[$col] : null;
            }
            $rows_out[] = $obj;
        }
    }

    return $rows_out;
}

/**
 * Convert a cell reference like "A1", "AB42", "ZZ100" to a 0-based column index.
 * Row number is ignored.
 */
function _mm_xlsx_col_index($ref) {
    // Strip digits from the end
    preg_match('/^([A-Za-z]+)/', $ref, $m);
    if (empty($m[1])) return 0;

    $letters = strtoupper($m[1]);
    $index   = 0;
    $len     = strlen($letters);
    for ($i = 0; $i < $len; $i++) {
        $index = $index * 26 + (ord($letters[$i]) - 64); // A=1
    }
    return $index - 1; // 0-based
}
