<?php
/**
 * Plugin Name: WC Product Delete Redirects
 * Description: אשף מחיקה למוצרי WooCommerce + שמירת הפניות מה-URL הישן ליעד (קטגוריה ראשית/אחרת/URL מותאם). כולל עמוד ניהול ההפניות.
 * Version: 1.0.0
 * Author: You
 * Text Domain: wc-pdr
 */

if ( ! defined('ABSPATH') ) exit;

class WC_Product_Delete_Redirects {
    const OPTION_KEY = 'wc_pdr_rules';
    const NONCE_ACTION = 'wc_pdr_nonce_action';
    const PAGE_SLUG = 'wc_pdr_redirects';
    const WIZARD_SLUG = 'wc_pdr_wizard';

    public function __construct() {
        // ודא ש-WooCommerce קיים
        add_action('plugins_loaded', function () {
            if ( class_exists('WooCommerce') ) {
                $this->init();
            }
        });
    }

    private function init() {
        // ייזום מאגר כללים אם טרם קיים
        add_action('admin_init', function () {
            if ( get_option(self::OPTION_KEY) === false ) {
                add_option(self::OPTION_KEY, array(), false);
            }
        });

        // עמוד ניהול כללים
        add_action('admin_menu', function () {
            add_menu_page(
                __('Redirects', 'wc-pdr'),
                __('Product Redirects', 'wc-pdr'),
                'manage_woocommerce',
                self::PAGE_SLUG,
                array($this, 'render_rules_page'),
                'dashicons-randomize',
                56
            );
        });

        // הזרקת פעולה ברשימת המוצרים – החלפת קישור "אשפה" לקישור לאשף
        add_filter('post_row_actions', array($this, 'intercept_trash_link'), 10, 2);
        add_filter('page_row_actions', array($this, 'intercept_trash_link'), 10, 2); // ליתר ביטחון

        // רישום דף אשף (וירטואלי) – טיפול בבקשה
        add_action('admin_menu', function () {
            add_submenu_page(
                null,
                __('Delete Wizard', 'wc-pdr'),
                __('Delete Wizard', 'wc-pdr'),
                'manage_woocommerce',
                self::WIZARD_SLUG,
                array($this, 'render_wizard_page')
            );
        });

        // הפניה פרונטלית לפי הטבלאות ששמורות
        add_action('template_redirect', array($this, 'maybe_redirect_frontend'), 0);
    }

    /** ---------- Utils ---------- */

    private function get_rules() {
        $rules = get_option(self::OPTION_KEY, array());
        return is_array($rules) ? $rules : array();
    }

    private function save_rules($rules) {
        update_option(self::OPTION_KEY, $rules, false);
    }

    private function current_request_path() {
        $req = isset($_SERVER['REQUEST_URI']) ? wp_unslash($_SERVER['REQUEST_URI']) : '/';
        // הורד פרמטרים לשווא להשוואה נקיה:
        $parts = wp_parse_url($req);
        $path  = isset($parts['path']) ? trailingslashit($parts['path']) : '/';
        return $path;
    }

    private function url_to_path($url) {
        $parts = wp_parse_url($url);
        return isset($parts['path']) ? trailingslashit($parts['path']) : '/';
    }

    /** ---------- Admin: intercept trash ---------- */

    public function intercept_trash_link($actions, $post) {
        if ( $post->post_type !== 'product' ) return $actions;
        if ( ! current_user_can('delete_post', $post->ID) ) return $actions;

        // שנה את פעולה "אשפה" שתקפיץ אשף
        if ( isset($actions['trash']) ) {
            $wizard_url = add_query_arg(
                array(
                    'page'   => self::WIZARD_SLUG,
                    'post'   => $post->ID,
                    '_wpnonce' => wp_create_nonce(self::NONCE_ACTION),
                ),
                admin_url('admin.php')
            );
            $actions['trash'] = sprintf(
                '<a href="%s" class="submitdelete aria-button-if-js" aria-label="%s">%s</a>',
                esc_url($wizard_url),
                esc_attr__('Open delete wizard', 'wc-pdr'),
                esc_html__('Trash', 'default')
            );
        }

        // תמיכה גם במחיקה ישירה (לאשפה קבועה) – אופציונלי
        if ( isset($actions['delete']) ) {
            $wizard_url = add_query_arg(
                array(
                    'page'   => self::WIZARD_SLUG,
                    'post'   => $post->ID,
                    'delete' => 1,
                    '_wpnonce' => wp_create_nonce(self::NONCE_ACTION),
                ),
                admin_url('admin.php')
            );
            $actions['delete'] = sprintf(
                '<a href="%s" class="aria-button-if-js" style="color:#a00;">%s</a>',
                esc_url($wizard_url),
                esc_html__('Delete Permanently (Wizard)', 'wc-pdr')
            );
        }

        return $actions;
    }

    /** ---------- Admin: Wizard UI ---------- */

    public function render_wizard_page() {
        if ( ! current_user_can('delete_posts') ) wp_die(__('Insufficient permissions.', 'wc-pdr'));
        $post_id = isset($_GET['post']) ? absint($_GET['post']) : 0;
        if ( ! $post_id || get_post_type($post_id) !== 'product' ) {
            wp_die(__('Invalid product.', 'wc-pdr'));
        }
        if ( empty($_GET['_wpnonce']) || ! wp_verify_nonce($_GET['_wpnonce'], self::NONCE_ACTION) ) {
            wp_die(__('Security check failed.', 'wc-pdr'));
        }
        $delete_permanently = !empty($_GET['delete']);

        // אם שלחו את הטופס
        if ( 'POST' === $_SERVER['REQUEST_METHOD'] && isset($_POST['wc_pdr_submit']) ) {
            check_admin_referer(self::NONCE_ACTION);
            $choice = sanitize_text_field($_POST['wc_pdr_choice'] ?? '');
            $target_url = '';

            // 1) קטגוריה ראשית של המוצר
            if ( $choice === 'primary' ) {
                $target_url = $this->get_primary_category_url($post_id);
            }
            // 2) קטגוריה אחרת
            elseif ( $choice === 'category' ) {
                $term_id = isset($_POST['wc_pdr_cat']) ? absint($_POST['wc_pdr_cat']) : 0;
                if ( $term_id ) {
                    $target_url = get_term_link($term_id, 'product_cat');
                }
            }
            // 3) URL מותאם
            elseif ( $choice === 'custom' ) {
                $target_url = esc_url_raw($_POST['wc_pdr_custom'] ?? '');
            }

            if ( empty($target_url) || is_wp_error($target_url) ) {
                $this->admin_error(__('Please select a valid redirect target.', 'wc-pdr'));
                $this->render_wizard_form($post_id, $delete_permanently);
                return;
            }

            // קבל את ה-URL הנוכחי של המוצר לפני מחיקה
            $from_url  = get_permalink($post_id);
            $from_path = $this->url_to_path($from_url);
            $to_url    = $target_url;
            $code      = 301;

            // שמירת הכלל
            $rules = $this->get_rules();
            $rules[$from_path] = array(
                'from' => $from_path,
                'to'   => esc_url_raw($to_url),
                'code' => $code,
                'note' => 'Auto by delete wizard for product #' . $post_id,
                'time' => current_time('mysql'),
            );
            $this->save_rules($rules);

            // בצע מחיקה או אשפה
            if ( $delete_permanently ) {
                wp_delete_post($post_id, true);
            } else {
                wp_trash_post($post_id);
            }

            // חזרה לרשימת המוצרים עם הודעה
            $redirect = add_query_arg(array(
                'post_type' => 'product',
                'wc_pdr_msg' => 'saved',
            ), admin_url('edit.php'));
            wp_safe_redirect($redirect);
            exit;
        }

        // הצג את טופס האשף
        $this->render_wizard_form($post_id, $delete_permanently);
    }

    private function render_wizard_form($post_id, $delete_permanently) {
        $product = wc_get_product($post_id);
        $title   = $product ? $product->get_name() : get_the_title($post_id);

        // קטגוריות לבחירה
        $cats = get_terms(array(
            'taxonomy' => 'product_cat',
            'hide_empty' => false
        ));
        ?>
        <div class="wrap">
            <h1><?php echo esc_html__('Delete Product & Save Redirect', 'wc-pdr'); ?></h1>
            <p><?php echo esc_html(sprintf(__('You are about to delete: "%s". Choose where to redirect visitors who land on its old URL.', 'wc-pdr'), $title)); ?></p>

            <form method="post">
                <?php wp_nonce_field(self::NONCE_ACTION); ?>
                <table class="form-table" role="presentation">
                    <tbody>
                        <tr>
                            <th scope="row"><?php _e('Redirect Target', 'wc-pdr'); ?></th>
                            <td>
                                <label style="display:block;margin-bottom:6px;">
                                    <input type="radio" name="wc_pdr_choice" value="primary" checked>
                                    <?php _e('Product’s primary category', 'wc-pdr'); ?>
                                    <small style="opacity:.7;display:block;">
                                        <?php echo esc_html($this->get_primary_category_label($post_id)); ?>
                                    </small>
                                </label>

                                <label style="display:block;margin-bottom:6px;">
                                    <input type="radio" name="wc_pdr_choice" value="category">
                                    <?php _e('Choose another category', 'wc-pdr'); ?>
                                    <br>
                                    <select name="wc_pdr_cat" style="min-width:260px;margin-top:6px;">
                                        <option value=""><?php _e('Select category…', 'wc-pdr'); ?></option>
                                        <?php
                                        if ( ! empty($cats) && ! is_wp_error($cats) ) {
                                            foreach ($cats as $cat) {
                                                printf('<option value="%d">%s</option>', $cat->term_id, esc_html($cat->name));
                                            }
                                        }
                                        ?>
                                    </select>
                                </label>

                                <label style="display:block;margin-bottom:6px;">
                                    <input type="radio" name="wc_pdr_choice" value="custom">
                                    <?php _e('Custom URL', 'wc-pdr'); ?>
                                    <br>
                                    <input type="url" name="wc_pdr_custom" placeholder="https://example.com/..." style="min-width:360px;margin-top:6px;">
                                </label>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><?php _e('Deletion type', 'wc-pdr'); ?></th>
                            <td>
                                <?php echo $delete_permanently
                                    ? '<strong style="color:#a00;">' . esc_html__('Delete permanently', 'wc-pdr') . '</strong>'
                                    : esc_html__('Move to Trash', 'wc-pdr'); ?>
                            </td>
                        </tr>
                    </tbody>
                </table>

                <p class="submit">
                    <button type="submit" name="wc_pdr_submit" class="button button-primary">
                        <?php _e('Save redirect & delete', 'wc-pdr'); ?>
                    </button>
                    <a href="<?php echo esc_url( admin_url('edit.php?post_type=product') ); ?>" class="button"><?php _e('Cancel', 'wc-pdr'); ?></a>
                </p>
            </form>
        </div>
        <?php
    }

    private function get_primary_category_label($post_id) {
        $url = $this->get_primary_category_url($post_id);
        if ( ! $url || is_wp_error($url) ) return __('(No primary category found; will use first assigned)', 'wc-pdr');
        $term = $this->get_primary_term($post_id);
        return $term ? sprintf(__('Primary: %s', 'wc-pdr'), $term->name) : __('(First assigned category)', 'wc-pdr');
    }

    private function get_primary_category_url($post_id) {
        $term = $this->get_primary_term($post_id);
        if ( $term && ! is_wp_error($term) ) {
            return get_term_link($term, 'product_cat');
        }
        // fallback: הקטגוריה הראשונה המשויכת
        $terms = wp_get_post_terms($post_id, 'product_cat');
        if ( ! empty($terms) && ! is_wp_error($terms) ) {
            return get_term_link($terms[0], 'product_cat');
        }
        // fallback: דף החנות
        return wc_get_page_permalink('shop');
    }

    private function get_primary_term($post_id) {
        // אם יש Yoast Primary Category
        if ( class_exists('WPSEO_Primary_Term') ) {
            $wpseo_primary_term = new WPSEO_Primary_Term('product_cat', $post_id);
            $primary_term_id = $wpseo_primary_term->get_primary_term();
            if ( $primary_term_id && ! is_wp_error($primary_term_id) ) {
                $term = get_term($primary_term_id, 'product_cat');
                if ( $term && ! is_wp_error($term) ) return $term;
            }
        }
        // אחרת – נסה למצוא אב (אם יש)
        $terms = wp_get_post_terms($post_id, 'product_cat');
        if ( empty($terms) || is_wp_error($terms) ) return null;
        // העדף קטגוריה שהיא הורה (parent=0)
        foreach ($terms as $t) {
            if ( intval($t->parent) === 0 ) return $t;
        }
        return $terms[0];
    }

    /** ---------- Admin: Rules page ---------- */

    public function render_rules_page() {
        if ( ! current_user_can('manage_woocommerce') ) wp_die(__('Insufficient permissions.', 'wc-pdr'));

        // מחיקת כלל
        if ( isset($_GET['wc_pdr_delete_rule']) && isset($_GET['_wpnonce']) && wp_verify_nonce($_GET['_wpnonce'], self::NONCE_ACTION) ) {
            $key   = sanitize_text_field(wp_unslash($_GET['wc_pdr_delete_rule']));
            $rules = $this->get_rules();
            if ( isset($rules[$key]) ) {
                unset($rules[$key]);
                $this->save_rules($rules);
                $this->admin_updated(__('Rule deleted.', 'wc-pdr'));
            }
        }

        // עדכון/הוספת כלל ידנית
        if ( 'POST' === $_SERVER['REQUEST_METHOD'] && isset($_POST['wc_pdr_save_rule']) ) {
            check_admin_referer(self::NONCE_ACTION);
            $from = $this->url_to_path(esc_url_raw($_POST['from'] ?? ''));
            $to   = esc_url_raw($_POST['to'] ?? '');
            $code = intval($_POST['code'] ?? 301);
            if ( $from && $to ) {
                $rules = $this->get_rules();
                $rules[$from] = array(
                    'from' => $from,
                    'to'   => $to,
                    'code' => ($code === 302 ? 302 : 301),
                    'note' => sanitize_text_field($_POST['note'] ?? ''),
                    'time' => current_time('mysql'),
                );
                $this->save_rules($rules);
                $this->admin_updated(__('Rule saved.', 'wc-pdr'));
            } else {
                $this->admin_error(__('Both From and To are required.', 'wc-pdr'));
            }
        }

        $rules = $this->get_rules();
        ?>
        <div class="wrap">
            <h1><?php _e('Product Redirects', 'wc-pdr'); ?></h1>

            <?php if ( isset($_GET['wc_pdr_msg']) && $_GET['wc_pdr_msg']==='saved' ) $this->admin_updated(__('Redirect saved after deletion.', 'wc-pdr')); ?>

            <h2><?php _e('Add / Update Rule', 'wc-pdr'); ?></h2>
            <form method="post" style="margin-bottom:20px;">
                <?php wp_nonce_field(self::NONCE_ACTION); ?>
                <table class="form-table" role="presentation">
                    <tbody>
                        <tr>
                            <th><?php _e('From (old path)', 'wc-pdr'); ?></th>
                            <td><input type="text" name="from" placeholder="/product/old-product/" style="min-width:380px;" required></td>
                        </tr>
                        <tr>
                            <th><?php _e('To (target URL)', 'wc-pdr'); ?></th>
                            <td><input type="url" name="to" placeholder="<?php echo esc_attr(home_url('/category/...')); ?>" style="min-width:380px;" required></td>
                        </tr>
                        <tr>
                            <th><?php _e('HTTP Code', 'wc-pdr'); ?></th>
                            <td>
                                <select name="code">
                                    <option value="301">301 (Permanent)</option>
                                    <option value="302">302 (Temporary)</option>
                                </select>
                            </td>
                        </tr>
                        <tr>
                            <th><?php _e('Note', 'wc-pdr'); ?></th>
                            <td><input type="text" name="note" style="min-width:380px;" placeholder="<?php _e('Optional note…', 'wc-pdr'); ?>"></td>
                        </tr>
                    </tbody>
                </table>
                <p><button type="submit" name="wc_pdr_save_rule" class="button button-primary"><?php _e('Save Rule', 'wc-pdr'); ?></button></p>
            </form>

            <h2><?php _e('Saved Rules', 'wc-pdr'); ?></h2>
            <table class="widefat striped">
                <thead>
                    <tr>
                        <th><?php _e('From (path)', 'wc-pdr'); ?></th>
                        <th><?php _e('To (URL)', 'wc-pdr'); ?></th>
                        <th><?php _e('Code', 'wc-pdr'); ?></th>
                        <th><?php _e('Note', 'wc-pdr'); ?></th>
                        <th><?php _e('Time', 'wc-pdr'); ?></th>
                        <th><?php _e('Actions', 'wc-pdr'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ( empty($rules) ) : ?>
                        <tr><td colspan="6"><?php _e('No rules yet.', 'wc-pdr'); ?></td></tr>
                    <?php else: foreach ($rules as $key => $r): ?>
                        <tr>
                            <td><code><?php echo esc_html($r['from']); ?></code></td>
                            <td><a href="<?php echo esc_url($r['to']); ?>" target="_blank" rel="noopener"><?php echo esc_html($r['to']); ?></a></td>
                            <td><?php echo intval($r['code']); ?></td>
                            <td><?php echo esc_html($r['note'] ?? ''); ?></td>
                            <td><?php echo esc_html($r['time'] ?? ''); ?></td>
                            <td>
                                <?php
                                $del_url = wp_nonce_url(
                                    add_query_arg(array('wc_pdr_delete_rule' => rawurlencode($key)), menu_page_url(self::PAGE_SLUG, false)),
                                    self::NONCE_ACTION
                                );
                                ?>
                                <a href="<?php echo esc_url($del_url); ?>" class="button-link-delete" onclick="return confirm('<?php echo esc_js(__('Delete this rule?', 'wc-pdr')); ?>');"><?php _e('Delete', 'wc-pdr'); ?></a>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
        <?php
    }

    private function admin_updated($msg) {
        printf('<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html($msg));
    }
    private function admin_error($msg) {
        printf('<div class="notice notice-error"><p>%s</p></div>', esc_html($msg));
    }

    /** ---------- Frontend: perform redirects ---------- */

    public function maybe_redirect_frontend() {
        // התאמה לפי path (כולל טריילינג סלאש)
        $path  = $this->current_request_path();
        $rules = $this->get_rules();
        if ( isset($rules[$path]) ) {
            $rule = $rules[$path];
            $code = isset($rule['code']) ? intval($rule['code']) : 301;
            wp_redirect($rule['to'], $code);
            exit;
        }
    }
}

new WC_Product_Delete_Redirects();
