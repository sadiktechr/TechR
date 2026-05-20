<?php
/**
 * Plugin Name: WC Paid Registration
 * Plugin URI:  https://example.com 
 * Description: Make WooCommerce registration paid by forcing a registration fee product checkout before account creation.
 * Version:     1.0.1
 * Author:      TechR
 * Author URI:  https://example.com 
 * Text Domain: wc-paid-registration
 * Domain Path: /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WC_Paid_Registration {

    const OPTION_PRODUCT_ID   = 'wc_paid_registration_product_id';
    const OPTION_ENABLE_PLANS = 'wc_paid_registration_enable_plans';
    const OPTION_PLAN_IDS     = 'wc_paid_registration_plan_product_ids';
    const TRANSIENT_PREFIX    = 'wc_paid_registration_';
    const SESSION_TOKEN       = 'wc_paid_registration_token';

    public function __construct() {
        add_action( 'plugins_loaded', array( $this, 'check_dependencies' ) );
        
        // Intercept registration form submission BEFORE user creation
        add_action( 'template_redirect', array( $this, 'handle_registration_redirect' ), 1 );
        
        // Show plan selection or notice on registration form
        add_action( 'woocommerce_register_form', array( $this, 'show_registration_notice' ) );
        
        // Save registration token to order for tracking
        add_action( 'woocommerce_checkout_update_order_meta', array( $this, 'save_registration_token_to_order' ), 10, 2 );
        
        // Create user account after successful payment (completed or processing status)
        add_action( 'woocommerce_order_status_completed', array( $this, 'maybe_complete_registration_order' ), 10, 1 );
        add_action( 'woocommerce_order_status_processing', array( $this, 'maybe_complete_registration_order' ), 10, 1 );
        
        // Admin menu and settings
        add_action( 'admin_menu', array( $this, 'register_admin_menu' ) );
        add_action( 'admin_init', array( $this, 'register_settings' ) );
    }

    public function check_dependencies() {
        if ( ! class_exists( 'WooCommerce' ) ) {
            add_action( 'admin_notices', array( $this, 'admin_notice_woocommerce_required' ) );
        }
    }

    public function admin_notice_woocommerce_required() {
        echo '<div class="notice notice-error"><p>' . esc_html__( 'WC Paid Registration requires WooCommerce to be installed and active.', 'wc-paid-registration' ) . '</p></div>';
    }

    public function register_admin_menu() {
        add_submenu_page(
            'woocommerce',
            __( 'Paid Registration', 'wc-paid-registration' ),
            __( 'Paid Registration', 'wc-paid-registration' ),
            'manage_options',
            'wc-paid-registration',
            array( $this, 'render_settings_page' )
        );
    }

    public function register_settings() {
        register_setting( 'wc_paid_registration_settings', self::OPTION_PRODUCT_ID, array( 'type' => 'integer', 'sanitize_callback' => 'absint', 'default' => 0 ) );
        register_setting( 'wc_paid_registration_settings', self::OPTION_ENABLE_PLANS, array( 'sanitize_callback' => 'rest_sanitize_boolean', 'default' => false ) );
        register_setting( 'wc_paid_registration_settings', self::OPTION_PLAN_IDS, array( 'sanitize_callback' => array( $this, 'sanitize_product_id_array' ), 'default' => array() ) );
        
        add_settings_section( 'wc_paid_registration_section', __( 'Paid Registration Settings', 'wc-paid-registration' ), null, 'wc-paid-registration' );
        
        add_settings_field(
            self::OPTION_ENABLE_PLANS,
            __( 'Enable membership plan selection', 'wc-paid-registration' ),
            array( $this, 'render_enable_plans_field' ),
            'wc-paid-registration',
            'wc_paid_registration_section'
        );
        
        add_settings_field(
            self::OPTION_PRODUCT_ID,
            __( 'Default Registration Fee Product', 'wc-paid-registration' ),
            array( $this, 'render_product_id_field' ),
            'wc-paid-registration',
            'wc_paid_registration_section'
        );
        
        add_settings_field(
            self::OPTION_PLAN_IDS,
            __( 'Membership Plan Products', 'wc-paid-registration' ),
            array( $this, 'render_plan_products_field' ),
            'wc-paid-registration',
            'wc_paid_registration_section'
        );
    }

    public function render_product_id_field() {
        $product_id = absint( get_option( self::OPTION_PRODUCT_ID, 0 ) );
        $products   = $this->get_product_options();
        
        echo '<select id="' . esc_attr( self::OPTION_PRODUCT_ID ) . '" name="' . esc_attr( self::OPTION_PRODUCT_ID ) . '" class="regular-text">';
        echo '<option value="0">' . esc_html__( 'Select a default registration fee product', 'wc-paid-registration' ) . '</option>';
        foreach ( $products as $id => $label ) {
            printf( '<option value="%1$d" %2$s>%3$s</option>', $id, selected( $product_id, $id, false ), esc_html( $label ) );
        }
        echo '</select>';
        echo '<p class="description">' . esc_html__( 'Choose a WooCommerce product to act as the default registration fee. This will remain available if plan selection is disabled or no plan is selected.', 'wc-paid-registration' ) . '</p>';
    }

    public function render_enable_plans_field() {
        $enabled = get_option( self::OPTION_ENABLE_PLANS, false );
        echo '<input type="hidden" name="' . esc_attr( self::OPTION_ENABLE_PLANS ) . '" value="0" />';
        printf(
            '<label><input type="checkbox" name="%1$s" value="1" %2$s /> %3$s</label>',
            esc_attr( self::OPTION_ENABLE_PLANS ),
            checked( $enabled, true, false ),
            esc_html__( 'Allow registrants to choose a membership plan during registration.', 'wc-paid-registration' )
        );
        echo '<p class="description">' . esc_html__( 'If enabled, the registration form will show plan options. If disabled or no plan is chosen, the default fee product is used.', 'wc-paid-registration' ) . '</p>';
    }

    public function render_plan_products_field() {
        $plan_ids = get_option( self::OPTION_PLAN_IDS, array() );
        $products = $this->get_product_options();
        $enabled  = get_option( self::OPTION_ENABLE_PLANS, false );
        
        echo '<input type="hidden" name="' . esc_attr( self::OPTION_PLAN_IDS ) . '[]" value="" />';

        if ( ! $enabled ) {
            echo '<p class="description">' . esc_html__( 'Membership plan selection is disabled. Enable it above to choose plan products.', 'wc-paid-registration' ) . '</p>';
            return;
        }

        if ( empty( $products ) ) {
            echo '<p class="description">' . esc_html__( 'No products are available to select as membership plans.', 'wc-paid-registration' ) . '</p>';
            return;
        }

        foreach ( $products as $id => $label ) {
            printf(
                '<label style="display:block;margin-bottom:.4em;"><input type="checkbox" name="%1$s[]" value="%2$d" %3$s /> %4$s</label>',
                esc_attr( self::OPTION_PLAN_IDS ),
                $id,
                checked( in_array( $id, $plan_ids, true ), true, false ),
                esc_html( $label )
            );
        }

        echo '<p class="description">' . esc_html__( 'Select one or more WooCommerce products that customers can choose as membership plans during registration.', 'wc-paid-registration' ) . '</p>';
    }

    public function sanitize_product_id_array( $input ) {
        if ( ! is_array( $input ) ) {
            return array();
        }
        return array_values( array_filter( array_map( 'absint', $input ) ) );
    }

    private function get_product_options() {
        $options = array();
        $products = get_posts( array(
            'post_type'      => 'product',
            'posts_per_page' => -1,
            'orderby'        => 'title',
            'order'          => 'ASC',
            'post_status'    => 'publish',
        ) );

        foreach ( $products as $product_post ) {
            $product = wc_get_product( $product_post->ID );
            if ( ! $product ) {
                continue;
            }
            $options[ $product_post->ID ] = sprintf( '%s (%s)', $product_post->post_title, wc_price( $product->get_price() ) );
        }

        return $options;
    }

    public function render_settings_page() {
        ?>
        <div class="wrap">
            <h1><?php esc_html_e( 'Paid Registration', 'wc-paid-registration' ); ?></h1>
            <form method="post" action="options.php">
                <?php
                settings_fields( 'wc_paid_registration_settings' );
                do_settings_sections( 'wc-paid-registration' );
                submit_button();
                ?>
            </form>
        </div>
        <?php
    }

    public function render_plan_selection_field() {
        $plan_ids = get_option( self::OPTION_PLAN_IDS, array() );
        if ( empty( $plan_ids ) ) {
            return;
        }

        $plans = array();
        foreach ( $plan_ids as $plan_id ) {
            $plan = wc_get_product( $plan_id );
            if ( $plan && $plan->is_purchasable() ) {
                $plans[ $plan_id ] = sprintf( '%s (%s)', $plan->get_name(), wc_price( $plan->get_price() ) );
            }
        }

        if ( empty( $plans ) ) {
            return;
        }

        echo '<p class="form-row form-row-wide">';
        echo '<label for="wc_paid_registration_plan_id">' . esc_html__( 'Choose a membership plan', 'wc-paid-registration' ) . ' <span class="required">*</span></label>';
        echo '<select name="wc_paid_registration_plan_id" id="wc_paid_registration_plan_id" class="input-text" required>';
        echo '<option value="">' . esc_html__( 'Select a plan', 'wc-paid-registration' ) . '</option>';
        foreach ( $plans as $plan_id => $label ) {
            printf( '<option value="%1$d">%2$s</option>', $plan_id, esc_html( $label ) );
        }
        echo '</select></p>';
    }

    public function show_registration_notice() {
        $plan_ids   = get_option( self::OPTION_PLAN_IDS, array() );
        $use_plans  = get_option( self::OPTION_ENABLE_PLANS, false );
        $product_id = absint( get_option( self::OPTION_PRODUCT_ID, 0 ) );

        if ( $use_plans && ! empty( $plan_ids ) ) {
            echo '<p class="woocommerce-info">' . esc_html__( 'A paid membership is required to complete registration. Please choose a membership plan below.', 'wc-paid-registration' ) . '</p>';
            $this->render_plan_selection_field();
            return;
        }

        if ( $product_id ) {
            $product = wc_get_product( $product_id );
            if ( $product ) {
                $price = wc_price( $product->get_price() );
                echo '<p class="woocommerce-info">' . sprintf( esc_html__( 'A registration fee of %1$s is required. You will be redirected to checkout after submitting registration.', 'wc-paid-registration' ), wp_kses_post( $price ) ) . '</p>';
            }
        }
    }

    /**
     * Handle registration form submission - intercept BEFORE user creation
     */
    public function handle_registration_redirect() {
        // Only process on account page with POST request
        if ( ! is_account_page() ) {
            return;
        }

        if ( 'POST' !== strtoupper( $_SERVER['REQUEST_METHOD'] ) ) {
            return;
        }

        // Check for registration form submission
        if ( empty( $_POST['register'] ) && empty( $_POST['woocommerce-register-nonce'] ) ) {
            return;
        }

        // Verify nonce if present
        if ( isset( $_POST['woocommerce-register-nonce'] ) && ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['woocommerce-register-nonce'] ) ), 'woocommerce-register' ) ) {
            return;
        }

        // Get and validate required fields
        if ( ! isset( $_POST['username'], $_POST['email'] ) ) {
            return;
        }

        $username = sanitize_user( wp_unslash( $_POST['username'] ), true );
        $email    = sanitize_email( wp_unslash( $_POST['email'] ) );
        $password = isset( $_POST['password'] ) ? wp_unslash( $_POST['password'] ) : '';

        // Validate username
        if ( empty( $username ) ) {
            wc_add_notice( __( 'Please enter a username.', 'wc-paid-registration' ), 'error' );
            return;
        }

        if ( username_exists( $username ) ) {
            wc_add_notice( __( 'This username is already registered.', 'wc-paid-registration' ), 'error' );
            return;
        }

        // Validate email
        if ( empty( $email ) || ! is_email( $email ) ) {
            wc_add_notice( __( 'Please enter a valid email address.', 'wc-paid-registration' ), 'error' );
            return;
        }

        if ( email_exists( $email ) ) {
            wc_add_notice( __( 'This email is already registered.', 'wc-paid-registration' ), 'error' );
            return;
        }

        // Validate password
        if ( ! empty( $password ) && strlen( $password ) < 6 ) {
            wc_add_notice( __( 'Password must be at least 6 characters.', 'wc-paid-registration' ), 'error' );
            return;
        }

        // Determine which product to charge
        $default_product = absint( get_option( self::OPTION_PRODUCT_ID, 0 ) );
        $plan_ids        = get_option( self::OPTION_PLAN_IDS, array() );
        $use_plans       = get_option( self::OPTION_ENABLE_PLANS, false );
        $selected_product = $default_product;

        if ( $use_plans && ! empty( $plan_ids ) ) {
            $selected_plan = isset( $_POST['wc_paid_registration_plan_id'] ) ? absint( $_POST['wc_paid_registration_plan_id'] ) : 0;
            
            if ( $selected_plan && in_array( $selected_plan, $plan_ids, true ) ) {
                $selected_product = $selected_plan;
            } elseif ( $selected_plan === 0 || $selected_plan === '' ) {
                wc_add_notice( __( 'Please select a membership plan to continue.', 'wc-paid-registration' ), 'error' );
                return;
            } else {
                wc_add_notice( __( 'Invalid membership plan selected.', 'wc-paid-registration' ), 'error' );
                return;
            }
        }

        // Validate selected product
        if ( ! $selected_product ) {
            wc_add_notice( __( 'A registration fee product is not configured. Please contact the site administrator.', 'wc-paid-registration' ), 'error' );
            return;
        }

        $selected_product_obj = wc_get_product( $selected_product );
        if ( ! $selected_product_obj || ! $selected_product_obj->is_purchasable() ) {
            wc_add_notice( __( 'The selected registration product is not purchasable.', 'wc-paid-registration' ), 'error' );
            return;
        }

        // If there are any errors, don't proceed
        if ( wc_notice_count( 'error' ) > 0 ) {
            return;
        }

        // Initialize cart if needed
        if ( ! did_action( 'woocommerce_init' ) || ! WC()->cart ) {
            wc_add_notice( __( 'Unable to initialize the cart. Please try again.', 'wc-paid-registration' ), 'error' );
            return;
        }

        // Prepare registration data to store temporarily
        $registration_data = array(
            'username'         => $username,
            'email'            => $email,
            'password'         => $password,
            'plan_product_id'  => $selected_product,
            'first_name'       => isset( $_POST['first_name'] ) ? sanitize_text_field( wp_unslash( $_POST['first_name'] ) ) : '',
            'last_name'        => isset( $_POST['last_name'] ) ? sanitize_text_field( wp_unslash( $_POST['last_name'] ) ) : '',
            'billing_phone'    => isset( $_POST['phone'] ) ? sanitize_text_field( wp_unslash( $_POST['phone'] ) ) : '',
        );

        // Generate unique token and store registration data
        $token = wp_generate_password( 20, false );
        set_transient( self::TRANSIENT_PREFIX . $token, $registration_data, HOUR_IN_SECONDS );

        // Store token in session for later retrieval
        WC()->session->set( self::SESSION_TOKEN, $token );

        // Clear cart and add registration product
        WC()->cart->empty_cart();
        WC()->cart->add_to_cart( $selected_product, 1 );

        // Redirect to checkout - NO user account created yet!
        wp_safe_redirect( wc_get_checkout_url() );
        exit;
    }

    public function save_registration_token_to_order( $order_id ) {
        if ( ! class_exists( 'WC_Session' ) || ! WC()->session ) {
            return;
        }

        $token = WC()->session->get( self::SESSION_TOKEN );
        if ( ! $token ) {
            return;
        }

        update_post_meta( $order_id, '_wc_paid_registration_token', sanitize_text_field( $token ) );
    }

    public function maybe_complete_registration_order( $order_id ) {
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return;
        }

        $token = get_post_meta( $order_id, '_wc_paid_registration_token', true );
        if ( ! $token ) {
            return;
        }

        $registration_data = get_transient( self::TRANSIENT_PREFIX . $token );
        if ( ! $registration_data || ! is_array( $registration_data ) ) {
            $order->add_order_note( __( 'Registration data expired or was not found. Account creation could not be completed.', 'wc-paid-registration' ) );
            delete_post_meta( $order_id, '_wc_paid_registration_token' );
            return;
        }

        // Check if user already exists (safety check)
        if ( username_exists( $registration_data['username'] ) || email_exists( $registration_data['email'] ) ) {
            $order->add_order_note( __( 'A user account already exists for this registration data.', 'wc-paid-registration' ) );
            delete_transient( self::TRANSIENT_PREFIX . $token );
            delete_post_meta( $order_id, '_wc_paid_registration_token' );
            return;
        }

        // Create the user account NOW (after payment)
        $user_id = wc_create_new_customer( 
            $registration_data['email'], 
            $registration_data['username'], 
            $registration_data['password'] 
        );

        if ( is_wp_error( $user_id ) ) {
            $order->add_order_note( sprintf( __( 'Unable to create user account: %s', 'wc-paid-registration' ), $user_id->get_error_message() ) );
            delete_transient( self::TRANSIENT_PREFIX . $token );
            delete_post_meta( $order_id, '_wc_paid_registration_token' );
            return;
        }

        // Update user meta
        if ( ! empty( $registration_data['first_name'] ) ) {
            update_user_meta( $user_id, 'first_name', sanitize_text_field( $registration_data['first_name'] ) );
        }
        if ( ! empty( $registration_data['last_name'] ) ) {
            update_user_meta( $user_id, 'last_name', sanitize_text_field( $registration_data['last_name'] ) );
        }
        if ( ! empty( $registration_data['billing_phone'] ) ) {
            update_user_meta( $user_id, 'billing_phone', sanitize_text_field( $registration_data['billing_phone'] ) );
        }

        // Link order to customer
        $order->set_customer_id( $user_id );
        $order->save();

        // Send user notification
        wp_new_user_notification( $user_id, null, 'both' );

        // Clean up
        delete_transient( self::TRANSIENT_PREFIX . $token );
        delete_post_meta( $order_id, '_wc_paid_registration_token' );

        $order->add_order_note( sprintf( __( 'Paid registration completed. User account created (ID: %d).', 'wc-paid-registration' ), $user_id ) );
    }
}

new WC_Paid_Registration();
