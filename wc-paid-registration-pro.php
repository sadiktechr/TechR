<?php
/**
 * Plugin Name: WC Paid Registration Pro
 * Plugin URI:  https://example.com/wc-paid-registration-pro
 * Description: Force payment before user account creation in WooCommerce. Supports membership plans.
 * Version:     2.0.0
 * Author:      TechR
 * Author URI:  https://example.com
 * Text Domain: wc-paid-registration-pro
 * Domain Path: /languages
 * Requires Plugins: woocommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WC_Paid_Registration_Pro {

    const OPTION_FEE_PRODUCT_ID    = 'wcpr_fee_product_id';
    const OPTION_ENABLE_PLANS      = 'wcpr_enable_plans';
    const OPTION_PLAN_IDS          = 'wcpr_plan_ids';
    const TRANSIENT_REG_DATA       = 'wcpr_reg_data_';
    const SESSION_REG_TOKEN        = 'wcpr_reg_token';
    const META_REG_TOKEN           = '_wcpr_reg_token';
    const META_PENDING_USER_ID     = '_wcpr_pending_user_id';

    private static $instance = null;

    public static function get_instance() {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action( 'plugins_loaded', array( $this, 'init' ), 20 );
    }

    public function init() {
        if ( ! class_exists( 'WooCommerce' ) ) {
            add_action( 'admin_notices', array( $this, 'woocommerce_required_notice' ) );
            return;
        }

        add_action( 'init', array( $this, 'start_session' ), 1 );
        add_action( 'template_redirect', array( $this, 'handle_registration_submit' ), 1 );
        add_filter( 'woocommerce_register_post', array( $this, 'block_default_registration' ), 1, 3 );
        add_filter( 'woocommerce_registration_errors', array( $this, 'add_validation_errors' ), 100, 3 );
        add_action( 'woocommerce_register_form', array( $this, 'display_plan_selection' ) );
        add_action( 'woocommerce_checkout_update_order_meta', array( $this, 'save_reg_token_to_order' ) );
        add_action( 'woocommerce_order_status_completed', array( $this, 'create_user_after_payment' ), 10, 1 );
        add_action( 'woocommerce_order_status_processing', array( $this, 'create_user_after_payment' ), 10, 1 );
        add_action( 'admin_menu', array( $this, 'add_admin_menu' ) );
        add_action( 'admin_init', array( $this, 'register_settings' ) );
        add_filter( 'woocommerce_cart_item_name', array( $this, 'show_registration_info_in_cart' ), 10, 3 );
    }

    public function start_session() {
        if ( ! session_id() && ! headers_sent() ) {
            if ( defined( 'WC_SESSION_HANDLER' ) ) {
                // Let WooCommerce handle sessions
            } else {
                @session_start();
            }
        }
    }

    public function woocommerce_required_notice() {
        echo '<div class="notice notice-error"><p><strong>WC Paid Registration Pro</strong> requires WooCommerce to be installed and active.</p></div>';
    }

    public function add_admin_menu() {
        add_submenu_page(
            'woocommerce',
            __( 'Paid Registration', 'wc-paid-registration-pro' ),
            __( 'Paid Registration', 'wc-paid-registration-pro' ),
            'manage_options',
            'wc-paid-registration-pro',
            array( $this, 'render_settings_page' )
        );
    }

    public function register_settings() {
        register_setting( 'wcpr_settings_group', self::OPTION_FEE_PRODUCT_ID, array(
            'type'              => 'integer',
            'sanitize_callback' => 'absint',
            'default'           => 0
        ));

        register_setting( 'wcpr_settings_group', self::OPTION_ENABLE_PLANS, array(
            'sanitize_callback' => 'rest_sanitize_boolean',
            'default'           => false
        ));

        register_setting( 'wcpr_settings_group', self::OPTION_PLAN_IDS, array(
            'sanitize_callback' => array( $this, 'sanitize_plan_ids' ),
            'default'           => array()
        ));

        add_settings_section(
            'wcpr_main_section',
            __( 'Settings', 'wc-paid-registration-pro' ),
            null,
            'wc-paid-registration-pro'
        );

        add_settings_field(
            self::OPTION_ENABLE_PLANS,
            __( 'Enable Plan Selection', 'wc-paid-registration-pro' ),
            array( $this, 'render_enable_plans_field' ),
            'wc-paid-registration-pro',
            'wcpr_main_section'
        );

        add_settings_field(
            self::OPTION_FEE_PRODUCT_ID,
            __( 'Default Registration Fee Product', 'wc-paid-registration-pro' ),
            array( $this, 'render_fee_product_field' ),
            'wc-paid-registration-pro',
            'wcpr_main_section'
        );

        add_settings_field(
            self::OPTION_PLAN_IDS,
            __( 'Membership Plan Products', 'wc-paid-registration-pro' ),
            array( $this, 'render_plan_products_field' ),
            'wc-paid-registration-pro',
            'wcpr_main_section'
        );
    }

    public function render_enable_plans_field() {
        $enabled = get_option( self::OPTION_ENABLE_PLANS, false );
        ?>
        <label>
            <input type="hidden" name="<?php echo esc_attr( self::OPTION_ENABLE_PLANS ); ?>" value="0">
            <input type="checkbox" name="<?php echo esc_attr( self::OPTION_ENABLE_PLANS ); ?>" value="1" <?php checked( $enabled, true ); ?>>
            <?php esc_html_e( 'Allow users to select a membership plan during registration', 'wc-paid-registration-pro' ); ?>
        </label>
        <p class="description"><?php esc_html_e( 'When enabled, users can choose from selected plan products. Otherwise, the default fee product is used.', 'wc-paid-registration-pro' ); ?></p>
        <?php
    }

    public function render_fee_product_field() {
        $selected = absint( get_option( self::OPTION_FEE_PRODUCT_ID, 0 ) );
        $products = $this->get_purchasable_products();
        ?>
        <select name="<?php echo esc_attr( self::OPTION_FEE_PRODUCT_ID ); ?>" class="regular-text">
            <option value="0"><?php esc_html_e( '— Select a product —', 'wc-paid-registration-pro' ); ?></option>
            <?php foreach ( $products as $id => $name ) : ?>
                <option value="<?php echo esc_attr( $id ); ?>" <?php selected( $selected, $id ); ?>><?php echo esc_html( $name ); ?></option>
            <?php endforeach; ?>
        </select>
        <p class="description"><?php esc_html_e( 'This product will be added to cart for registration if no plan is selected.', 'wc-paid-registration-pro' ); ?></p>
        <?php
    }

    public function render_plan_products_field() {
        $enabled = get_option( self::OPTION_ENABLE_PLANS, false );
        $selected = get_option( self::OPTION_PLAN_IDS, array() );
        $products = $this->get_purchasable_products();

        if ( ! $enabled ) {
            echo '<p class="description">' . esc_html__( 'Enable plan selection above to configure membership plans.', 'wc-paid-registration-pro' ) . '</p>';
            return;
        }

        if ( empty( $products ) ) {
            echo '<p class="description">' . esc_html__( 'No purchasable products found. Create some products first.', 'wc-paid-registration-pro' ) . '</p>';
            return;
        }

        echo '<div style="max-height: 300px; overflow-y: auto; border: 1px solid #ddd; padding: 10px;">';
        foreach ( $products as $id => $name ) {
            ?>
            <label style="display: block; margin-bottom: 8px;">
                <input type="checkbox" name="<?php echo esc_attr( self::OPTION_PLAN_IDS ); ?>[]" value="<?php echo esc_attr( $id ); ?>" <?php echo in_array( $id, $selected ) ? 'checked' : ''; ?>>
                <?php echo esc_html( $name ); ?>
            </label>
            <?php
        }
        echo '</div>';
        echo '<p class="description">' . esc_html_e( 'Select one or more products that will be available as membership plans during registration.', 'wc-paid-registration-pro' ) . '</p>';
        ?>
        <?php
    }

    public function sanitize_plan_ids( $input ) {
        if ( ! is_array( $input ) ) {
            return array();
        }
        return array_values( array_filter( array_map( 'absint', $input ) ) );
    }

    private function get_purchasable_products() {
        $products = array();
        $args = array(
            'post_type'      => 'product',
            'posts_per_page' => -1,
            'post_status'    => 'publish',
            'orderby'        => 'title',
            'order'          => 'ASC',
        );

        $query = new WP_Query( $args );
        if ( $query->have_posts() ) {
            while ( $query->have_posts() ) {
                $query->the_post();
                $product = wc_get_product( get_the_ID() );
                if ( $product && $product->is_purchasable() && $product->is_virtual() ) {
                    $price = $product->get_price();
                    $formatted_price = $price ? wc_price( $price ) : __( 'Free', 'wc-paid-registration-pro' );
                    $products[ get_the_ID() ] = sprintf( '%s (%s)', get_the_title(), $formatted_price );
                }
            }
            wp_reset_postdata();
        }

        return $products;
    }

    public function render_settings_page() {
        ?>
        <div class="wrap">
            <h1><?php esc_html_e( 'Paid Registration Settings', 'wc-paid-registration-pro' ); ?></h1>
            <form method="post" action="options.php">
                <?php
                settings_fields( 'wcpr_settings_group' );
                do_settings_sections( 'wc-paid-registration-pro' );
                submit_button();
                ?>
            </form>
            <hr>
            <h2><?php esc_html_e( 'How It Works', 'wc-paid-registration-pro' ); ?></h2>
            <ol>
                <li><?php esc_html_e( 'Create virtual products in WooCommerce for your registration fees or membership plans.', 'wc-paid-registration-pro' ); ?></li>
                <li><?php esc_html_e( 'Configure this page to select which products to use.', 'wc-paid-registration-pro' ); ?></li>
                <li><?php esc_html_e( 'When users register, they must select a plan (if enabled) and complete payment.', 'wc-paid-registration-pro' ); ?></li>
                <li><?php esc_html_e( 'User accounts are ONLY created after successful payment.', 'wc-paid-registration-pro' ); ?></li>
            </ol>
        </div>
        <?php
    }

    public function display_plan_selection() {
        $enable_plans = get_option( self::OPTION_ENABLE_PLANS, false );
        $plan_ids = get_option( self::OPTION_PLAN_IDS, array() );
        $fee_product_id = absint( get_option( self::OPTION_FEE_PRODUCT_ID, 0 ) );

        if ( $enable_plans && ! empty( $plan_ids ) ) {
            $plans = array();
            foreach ( $plan_ids as $plan_id ) {
                $product = wc_get_product( $plan_id );
                if ( $product && $product->is_purchasable() ) {
                    $price = $product->get_price();
                    $formatted_price = $price ? wc_price( $price ) : __( 'Free', 'wc-paid-registration-pro' );
                    $plans[ $plan_id ] = sprintf( '%s - %s', $product->get_name(), $formatted_price );
                }
            }

            if ( ! empty( $plans ) ) {
                ?>
                <p class="form-row form-row-wide">
                    <label for="wcpr_plan_id"><?php esc_html_e( 'Select Membership Plan', 'wc-paid-registration-pro' ); ?>
                        <span class="required">*</span>
                    </label>
                    <select name="wcpr_plan_id" id="wcpr_plan_id" class="input-text" required>
                        <option value=""><?php esc_html_e( '— Choose a plan —', 'wc-paid-registration-pro' ); ?></option>
                        <?php foreach ( $plans as $plan_id => $label ) : ?>
                            <option value="<?php echo esc_attr( $plan_id ); ?>"><?php echo esc_html( $label ); ?></option>
                        <?php endforeach; ?>
                    </select>
                </p>
                <p class="woocommerce-info">
                    <?php esc_html_e( 'You will be redirected to checkout to complete payment before your account is created.', 'wc-paid-registration-pro' ); ?>
                </p>
                <?php
                return;
            }
        }

        if ( $fee_product_id ) {
            $product = wc_get_product( $fee_product_id );
            if ( $product && $product->is_purchasable() ) {
                $price = $product->get_price();
                $formatted_price = $price ? wc_price( $price ) : __( 'Free', 'wc-paid-registration-pro' );
                ?>
                <p class="woocommerce-info">
                    <?php
                    printf(
                        esc_html__( 'A registration fee of %s is required. You will be redirected to checkout after submitting this form.', 'wc-paid-registration-pro' ),
                        $formatted_price
                    );
                    ?>
                </p>
                <?php
            }
        }
    }

    public function handle_registration_submit() {
        if ( ! is_account_page() && ! isset( $_POST['register'] ) && ! isset( $_POST['woocommerce-register-nonce'] ) ) {
            return;
        }

        if ( 'POST' !== strtoupper( $_SERVER['REQUEST_METHOD'] ) ) {
            return;
        }

        if ( ! isset( $_POST['email'], $_POST['username'] ) ) {
            return;
        }

        $nonce_field = isset( $_POST['woocommerce-register-nonce'] ) ? 'woocommerce-register-nonce' : 'register';
        if ( ! isset( $_POST[ $nonce_field ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ $nonce_field ] ) ), 'woocommerce-register' ) ) {
            if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ $nonce_field ] ) ), 'register' ) ) {
                return;
            }
        }

        $enable_plans = get_option( self::OPTION_ENABLE_PLANS, false );
        $plan_ids = get_option( self::OPTION_PLAN_IDS, array() );
        $fee_product_id = absint( get_option( self::OPTION_FEE_PRODUCT_ID, 0 ) );

        $product_id = $fee_product_id;

        if ( $enable_plans && ! empty( $plan_ids ) ) {
            if ( isset( $_POST['wcpr_plan_id'] ) ) {
                $selected_plan = absint( $_POST['wcpr_plan_id'] );
                if ( $selected_plan && in_array( $selected_plan, $plan_ids, true ) ) {
                    $product_id = $selected_plan;
                }
            }
        }

        if ( ! $product_id ) {
            wc_add_notice( __( 'Registration fee product is not configured. Please contact the site administrator.', 'wc-paid-registration-pro' ), 'error' );
            return;
        }

        $product = wc_get_product( $product_id );
        if ( ! $product || ! $product->is_purchasable() ) {
            wc_add_notice( __( 'The selected registration product is not available.', 'wc-paid-registration-pro' ), 'error' );
            return;
        }

        $email = sanitize_email( wp_unslash( $_POST['email'] ) );
        $username = sanitize_user( wp_unslash( $_POST['username'] ), true );
        $password = isset( $_POST['password'] ) ? wp_unslash( $_POST['password'] ) : wp_generate_password();
        $first_name = isset( $_POST['first_name'] ) ? sanitize_text_field( wp_unslash( $_POST['first_name'] ) ) : '';
        $last_name = isset( $_POST['last_name'] ) ? sanitize_text_field( wp_unslash( $_POST['last_name'] ) ) : '';

        if ( email_exists( $email ) ) {
            wc_add_notice( __( 'This email address is already registered.', 'wc-paid-registration-pro' ), 'error' );
            return;
        }

        if ( username_exists( $username ) ) {
            wc_add_notice( __( 'This username is already taken.', 'wc-paid-registration-pro' ), 'error' );
            return;
        }

        $reg_data = array(
            'email'        => $email,
            'username'     => $username,
            'password'     => $password,
            'first_name'   => $first_name,
            'last_name'    => $last_name,
            'product_id'   => $product_id,
            'timestamp'    => time(),
        );

        $token = wp_generate_password( 32, false );
        set_transient( self::TRANSIENT_REG_DATA . $token, $reg_data, 2 * HOUR_IN_SECONDS );

        if ( function_exists( 'WC' ) && WC()->session ) {
            WC()->session->set( self::SESSION_REG_TOKEN, $token );
        } elseif ( isset( $_SESSION ) ) {
            $_SESSION[ self::SESSION_REG_TOKEN ] = $token;
        }

        WC()->cart->empty_cart();
        WC()->cart->add_to_cart( $product_id, 1 );

        $redirect_url = wc_get_checkout_url();
        $redirect_url = add_query_arg( 'wcpr_reg', $token, $redirect_url );

        wp_safe_redirect( $redirect_url );
        exit;
    }

    public function block_default_registration( $username, $email, $errors ) {
        if ( isset( $_POST['wcpr_plan_id'] ) || isset( $_POST['register'] ) ) {
            $errors->add( 'registration_blocked', __( 'Please complete payment to create your account. You will be redirected to checkout.', 'wc-paid-registration-pro' ) );
        }
        return $errors;
    }

    public function add_validation_errors( $errors, $username, $email ) {
        if ( isset( $_POST['wcpr_plan_id'] ) || ( isset( $_POST['register'] ) && isset( $_POST['email'] ) ) ) {
            $errors->add( 'payment_required', __( 'Payment is required to complete registration. Please proceed to checkout.', 'wc-paid-registration-pro' ) );
        }
        return $errors;
    }

    public function save_reg_token_to_order( $order_id ) {
        $token = null;

        if ( function_exists( 'WC' ) && WC()->session ) {
            $token = WC()->session->get( self::SESSION_REG_TOKEN );
        } elseif ( isset( $_SESSION ) ) {
            $token = isset( $_SESSION[ self::SESSION_REG_TOKEN ] ) ? $_SESSION[ self::SESSION_REG_TOKEN ] : null;
        }

        if ( isset( $_GET['wcpr_reg'] ) ) {
            $token = sanitize_text_field( $_GET['wcpr_reg'] );
        }

        if ( $token ) {
            update_post_meta( $order_id, self::META_REG_TOKEN, sanitize_text_field( $token ) );
        }
    }

    public function create_user_after_payment( $order_id ) {
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return;
        }

        $token = get_post_meta( $order_id, self::META_REG_TOKEN, true );
        if ( ! $token ) {
            return;
        }

        $reg_data = get_transient( self::TRANSIENT_REG_DATA . $token );
        if ( ! $reg_data || ! is_array( $reg_data ) ) {
            $order->add_order_note( __( 'Registration data not found or expired. User account could not be created.', 'wc-paid-registration-pro' ) );
            delete_post_meta( $order_id, self::META_REG_TOKEN );
            return;
        }

        if ( email_exists( $reg_data['email'] ) ) {
            $order->add_order_note( sprintf(
                __( 'Email %s is already registered. Account not created again.', 'wc-paid-registration-pro' ),
                $reg_data['email']
            ));
            delete_transient( self::TRANSIENT_REG_DATA . $token );
            delete_post_meta( $order_id, self::META_REG_TOKEN );
            return;
        }

        $user_id = wc_create_new_customer(
            $reg_data['email'],
            $reg_data['username'],
            $reg_data['password'],
            array(
                'first_name' => $reg_data['first_name'],
                'last_name'  => $reg_data['last_name'],
            )
        );

        if ( is_wp_error( $user_id ) ) {
            $order->add_order_note( sprintf(
                __( 'Failed to create user account: %s', 'wc-paid-registration-pro' ),
                $user_id->get_error_message()
            ));
            return;
        }

        $order->set_customer_id( $user_id );
        $order->save();

        update_user_meta( $user_id, 'wcpr_registered_via_payment', true );
        update_user_meta( $user_id, 'wcpr_registration_order_id', $order_id );
        update_user_meta( $user_id, 'wcpr_plan_product_id', $reg_data['product_id'] );

        wp_new_user_notification( $user_id, null, 'both' );

        $product = wc_get_product( $reg_data['product_id'] );
        $product_name = $product ? $product->get_name() : __( 'Registration Fee', 'wc-paid-registration-pro' );

        $order->add_order_note( sprintf(
            __( 'User account created successfully after payment. Username: %s, Email: %s, Plan: %s', 'wc-paid-registration-pro' ),
            $reg_data['username'],
            $reg_data['email'],
            $product_name
        ));

        delete_transient( self::TRANSIENT_REG_DATA . $token );
        delete_post_meta( $order_id, self::META_REG_TOKEN );

        if ( function_exists( 'WC' ) && WC()->session ) {
            WC()->session->__unset( self::SESSION_REG_TOKEN );
        } elseif ( isset( $_SESSION ) ) {
            unset( $_SESSION[ self::SESSION_REG_TOKEN ] );
        }
    }

    public function show_registration_info_in_cart( $item_name, $cart_item, $cart_item_key ) {
        if ( is_checkout() && isset( $_GET['wcpr_reg'] ) ) {
            $token = sanitize_text_field( $_GET['wcpr_reg'] );
            $reg_data = get_transient( self::TRANSIENT_REG_DATA . $token );

            if ( $reg_data && isset( $reg_data['email'] ) ) {
                $item_name .= '<br/><small>' . sprintf(
                    esc_html__( 'Registering: %s', 'wc-paid-registration-pro' ),
                    esc_html( $reg_data['email'] )
                ) . '</small>';
            }
        }
        return $item_name;
    }
}

function wc_paid_registration_pro_init() {
    return WC_Paid_Registration_Pro::get_instance();
}
add_action( 'plugins_loaded', 'wc_paid_registration_pro_init' );
