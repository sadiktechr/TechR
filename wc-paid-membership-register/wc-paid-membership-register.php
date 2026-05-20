<?php
/**
 * Plugin Name: WC Paid Membership Register
 * Plugin URI:  https://example.com/wc-paid-membership-register
 * Description: Completely reimagined WooCommerce paid registration. Users MUST pay before account creation. No loopholes.
 * Version:     2.0.0
 * Author:      TechR
 * Author URI:  https://example.com
 * Text Domain: wc-paid-membership-register
 * Requires Plugins: woocommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Main Plugin Class
 * 
 * PHILOSOPHY:
 * 1. Block default registration completely
 * 2. Capture registration intent BEFORE user creation
 * 3. Force checkout flow
 * 4. Create user ONLY after payment confirmation
 */
class WC_Paid_Membership_Register {

    private static $instance = null;
    
    const TRANSIENT_REG_DATA = '_wcpmr_pending_reg_';
    const SESSION_TOKEN      = 'wcpmr_registration_token';
    const ORDER_META_TOKEN   = '_wcpmr_registration_token';
    
    public static function get_instance() {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        // Initialize only when WooCommerce is active
        add_action( 'plugins_loaded', array( $this, 'init' ), 20 );
    }

    public function init() {
        if ( ! class_exists( 'WooCommerce' ) ) {
            add_action( 'admin_notices', array( $this, 'wc_required_notice' ) );
            return;
        }

        // Admin Settings
        add_action( 'admin_menu', array( $this, 'add_admin_menu' ) );
        add_action( 'admin_init', array( $this, 'register_settings' ) );
        
        // Frontend Registration Flow
        add_action( 'template_redirect', array( $this, 'intercept_registration' ), 1 );
        add_filter( 'woocommerce_register_post', array( $this, 'block_default_registration' ), 1, 3 );
        add_filter( 'woocommerce_registration_errors', array( $this, 'force_payment_error' ), 1, 3 );
        
        // Add Plan Selection to Registration Form
        add_action( 'woocommerce_register_form_start', array( $this, 'render_plan_selector' ) );
        
        // Checkout & Order Completion
        add_action( 'woocommerce_checkout_update_order_meta', array( $this, 'attach_token_to_order' ) );
        add_action( 'woocommerce_order_status_completed', array( $this, 'create_user_after_payment' ) );
        add_action( 'woocommerce_order_status_processing', array( $this, 'create_user_after_payment' ) );
        
        // Cart Customization
        add_filter( 'woocommerce_get_item_data', array( $this, 'show_registration_info_in_cart' ), 10, 2 );
        
        // Cleanup
        add_action( 'woocommerce_order_status_cancelled', array( $this, 'cleanup_failed_registration' ) );
        add_action( 'woocommerce_order_status_refunded', array( $this, 'cleanup_failed_registration' ) );
    }

    public function wc_required_notice() {
        echo '<div class="notice notice-error"><p><strong>WC Paid Membership Register</strong> requires WooCommerce to be installed and active.</p></div>';
    }

    /**
     * ADMIN SETTINGS
     */
    public function add_admin_menu() {
        add_submenu_page(
            'woocommerce',
            __( 'Paid Registration', 'wc-paid-membership-register' ),
            __( 'Paid Registration', 'wc-paid-membership-register' ),
            'manage_options',
            'wc-paid-membership-register',
            array( $this, 'render_settings_page' )
        );
    }

    public function register_settings() {
        register_setting(
            'wcpmr_settings_group',
            'wcpmr_plans_enabled',
            array(
                'type'              => 'boolean',
                'sanitize_callback' => 'rest_sanitize_boolean',
                'default'           => false,
            )
        );

        register_setting(
            'wcpmr_settings_group',
            'wcpmr_default_product',
            array(
                'type'              => 'integer',
                'sanitize_callback' => 'absint',
                'default'           => 0,
            )
        );

        register_setting(
            'wcpmr_settings_group',
            'wcpmr_plan_products',
            array(
                'type'              => 'array',
                'sanitize_callback' => array( $this, 'sanitize_plan_ids' ),
                'default'           => array(),
            )
        );
    }

    public function sanitize_plan_ids( $input ) {
        if ( ! is_array( $input ) ) {
            return array();
        }
        return array_values( array_filter( array_map( 'absint', $input ) ) );
    }

    public function render_settings_page() {
        ?>
        <div class="wrap">
            <h1><?php esc_html_e( 'Paid Membership Registration Settings', 'wc-paid-membership-register' ); ?></h1>
            
            <form method="post" action="options.php">
                <?php settings_fields( 'wcpmr_settings_group' ); ?>
                
                <table class="form-table">
                    <tr>
                        <th scope="row">
                            <label for="wcpmr_plans_enabled"><?php esc_html_e( 'Enable Plan Selection', 'wc-paid-membership-register' ); ?></label>
                        </th>
                        <td>
                            <input type="checkbox" id="wcpmr_plans_enabled" name="wcpmr_plans_enabled" value="1" <?php checked( get_option( 'wcpmr_plans_enabled' ), true ); ?> />
                            <p class="description"><?php esc_html_e( 'Allow users to choose a membership plan during registration.', 'wc-paid-membership-register' ); ?></p>
                        </td>
                    </tr>
                    
                    <tr>
                        <th scope="row">
                            <label for="wcpmr_default_product"><?php esc_html_e( 'Default Registration Product', 'wc-paid-membership-register' ); ?></label>
                        </th>
                        <td>
                            <select id="wcpmr_default_product" name="wcpmr_default_product" class="regular-text">
                                <option value="0"><?php esc_html_e( '— Select a product —', 'wc-paid-membership-register' ); ?></option>
                                <?php $this->output_product_options( get_option( 'wcpmr_default_product', 0 ) ); ?>
                            </select>
                            <p class="description"><?php esc_html_e( 'This product will be used if plan selection is disabled or no plan is chosen.', 'wc-paid-membership-register' ); ?></p>
                        </td>
                    </tr>
                    
                    <tr>
                        <th scope="row">
                            <label><?php esc_html_e( 'Membership Plan Products', 'wc-paid-membership-register' ); ?></label>
                        </th>
                        <td>
                            <?php if ( ! get_option( 'wcpmr_plans_enabled' ) ) : ?>
                                <p class="description" style="color: #666;"><?php esc_html_e( 'Enable "Plan Selection" above to configure membership plans.', 'wc-paid-membership-register' ); ?></p>
                            <?php else: ?>
                                <div style="max-height: 300px; overflow-y: auto; border: 1px solid #ddd; padding: 10px;">
                                    <?php $this->output_plan_checkboxes(); ?>
                                </div>
                                <p class="description"><?php esc_html_e( 'Select one or more products that users can choose as membership plans.', 'wc-paid-membership-register' ); ?></p>
                            <?php endif; ?>
                        </td>
                    </tr>
                </table>
                
                <?php submit_button(); ?>
            </form>
            
            <hr style="margin: 40px 0;" />
            
            <h2><?php esc_html_e( 'How It Works', 'wc-paid-membership-register' ); ?></h2>
            <ol style="line-height: 1.8;">
                <li><?php esc_html_e( 'Create virtual products in WooCommerce for your registration fees or membership plans.', 'wc-paid-membership-register' ); ?></li>
                <li><?php esc_html_e( 'Configure this page to enable plan selection and choose your products.', 'wc-paid-membership-register' ); ?></li>
                <li><?php esc_html_e( 'When users register, they select a plan and are redirected to checkout.', 'wc-paid-membership-register' ); ?></li>
                <li><?php esc_html_e( 'NO user account is created until payment is successfully completed.', 'wc-paid-membership-register' ); ?></li>
                <li><?php esc_html_e( 'After payment, the user account is automatically created with their chosen plan.', 'wc-paid-membership-register' ); ?></li>
            </ol>
        </div>
        <?php
    }

    private function output_product_options( $selected_id = 0 ) {
        $products = $this->get_all_purchasable_products();
        
        if ( empty( $products ) ) {
            echo '<option disabled>' . esc_html__( 'No purchasable products found', 'wc-paid-membership-register' ) . '</option>';
            return;
        }
        
        foreach ( $products as $product ) {
            $price = $product->get_price_html();
            $selected = selected( $product->get_id(), $selected_id, false );
            printf(
                '<option value="%d" %s>%s - %s</option>',
                $product->get_id(),
                $selected,
                esc_html( $product->get_name() ),
                wp_kses( $price, array( 'span' => array( 'class' => array() ), 'del' => array(), 'ins' => array() ) )
            );
        }
    }

    private function output_plan_checkboxes() {
        $products = $this->get_all_purchasable_products();
        $selected_plans = get_option( 'wcpmr_plan_products', array() );
        
        if ( empty( $products ) ) {
            echo '<p style="color: #a00;">' . esc_html__( '⚠️ No purchasable products found. Please create products first!', 'wc-paid-membership-register' ) . '</p>';
            echo '<p>' . esc_html__( 'Go to Products → Add New to create your membership plans.', 'wc-paid-membership-register' ) . '</p>';
            return;
        }
        
        foreach ( $products as $product ) {
            $product_id = $product->get_id();
            $checked = in_array( $product_id, $selected_plans, true ) ? 'checked' : '';
            $price = $product->get_price_html();
            
            printf(
                '<label style="display: block; margin-bottom: 8px;"><input type="checkbox" name="wcpmr_plan_products[]" value="%d" %s /> <strong>%s</strong> - %s</label>',
                $product_id,
                $checked,
                esc_html( $product->get_name() ),
                wp_kses( $price, array( 'span' => array( 'class' => array() ), 'del' => array(), 'ins' => array() ) )
            );
        }
    }

    private function get_all_purchasable_products() {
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
                
                if ( $product && $product->is_purchasable() ) {
                    $products[] = $product;
                }
            }
            wp_reset_postdata();
        }
        
        return $products;
    }

    /**
     * FRONTEND REGISTRATION FLOW
     */
    public function render_plan_selector() {
        $plans_enabled = get_option( 'wcpmr_plans_enabled', false );
        $plan_ids = get_option( 'wcpmr_plan_products', array() );
        $default_product_id = get_option( 'wcpmr_default_product', 0 );
        
        // Only show selector if plans are enabled AND we have valid plans
        if ( ! $plans_enabled || empty( $plan_ids ) ) {
            // Show simple notice if using default product
            if ( $default_product_id ) {
                $product = wc_get_product( $default_product_id );
                if ( $product && $product->is_purchasable() ) {
                    echo '<div class="woocommerce-info" style="margin-bottom: 20px;">';
                    printf(
                        esc_html__( 'Registration requires payment of %s. You will be redirected to checkout after submitting this form.', 'wc-paid-membership-register' ),
                        wp_kses( $product->get_price_html(), array( 'span' => array( 'class' => array() ), 'del' => array(), 'ins' => array() ) )
                    );
                    echo '</div>';
                }
            }
            return;
        }
        
        // Build plan options
        $plans = array();
        foreach ( $plan_ids as $plan_id ) {
            $product = wc_get_product( $plan_id );
            if ( $product && $product->is_purchasable() ) {
                $plans[ $plan_id ] = array(
                    'name'  => $product->get_name(),
                    'price' => $product->get_price_html(),
                );
            }
        }
        
        if ( empty( $plans ) ) {
            return;
        }
        ?>
        <div class="wcpmr-plan-selector" style="margin: 20px 0; padding: 20px; background: #f9f9f9; border: 1px solid #ddd; border-radius: 4px;">
            <h3 style="margin-top: 0;"><?php esc_html_e( 'Choose Your Membership Plan', 'wc-paid-membership-register' ); ?></h3>
            <p class="description"><?php esc_html_e( 'Select a plan below. You will be required to complete payment before your account is created.', 'wc-paid-membership-register' ); ?></p>
            
            <p class="form-row form-row-wide">
                <label for="wcpmr_selected_plan"><?php esc_html_e( 'Membership Plan', 'wc-paid-membership-register' ); ?> <span class="required">*</span></label>
                <select name="wcpmr_selected_plan" id="wcpmr_selected_plan" class="input-text" required>
                    <option value=""><?php esc_html_e( '— Select a Plan —', 'wc-paid-membership-register' ); ?></option>
                    <?php foreach ( $plans as $plan_id => $plan_data ) : ?>
                        <option value="<?php echo esc_attr( $plan_id ); ?>">
                            <?php echo esc_html( $plan_data['name'] ); ?> - <?php echo wp_kses( $plan_data['price'], array( 'span' => array( 'class' => array() ), 'del' => array(), 'ins' => array() ) ); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </p>
            
            <div class="wcpmr-notice" style="margin-top: 15px; padding: 12px; background: #e7f3fe; border-left: 4px solid #2196F3; font-size: 13px;">
                <strong><?php esc_html_e( 'Important:', 'wc-paid-membership-register' ); ?></strong> 
                <?php esc_html_e( 'Your account will NOT be created until payment is completed successfully.', 'wc-paid-membership-register' ); ?>
            </div>
        </div>
        <?php
    }

    /**
     * CRITICAL: Intercept registration BEFORE WordPress creates user
     */
    public function intercept_registration() {
        // Only process on my-account page with registration form submission
        if ( ! is_account_page() ) {
            return;
        }
        
        // Check if this is a registration form submission
        if ( empty( $_POST['register'] ) && empty( $_POST['woocommerce-register-nonce'] ) ) {
            return;
        }
        
        // Verify nonce if present
        if ( ! empty( $_POST['woocommerce-register-nonce'] ) && ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['woocommerce-register-nonce'] ) ), 'woocommerce-register' ) ) {
            return;
        }
        
        // Get registration data
        $username = isset( $_POST['username'] ) ? sanitize_user( wp_unslash( $_POST['username'] ), true ) : '';
        $email    = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
        $password = isset( $_POST['password'] ) ? wp_unslash( $_POST['password'] ) : '';
        $first_name = isset( $_POST['first_name'] ) ? sanitize_text_field( wp_unslash( $_POST['first_name'] ) ) : '';
        $last_name  = isset( $_POST['last_name'] ) ? sanitize_text_field( wp_unslash( $_POST['last_name'] ) ) : '';
        $selected_plan = isset( $_POST['wcpmr_selected_plan'] ) ? absint( $_POST['wcpmr_selected_plan'] ) : 0;
        
        // Validate basic fields
        if ( empty( $username ) || empty( $email ) ) {
            return; // Let WooCommerce handle validation errors
        }
        
        // Determine which product to charge
        $product_id = $this->determine_registration_product( $selected_plan );
        
        if ( ! $product_id ) {
            wc_add_notice( __( 'Registration is currently unavailable. Please contact support.', 'wc-paid-membership-register' ), 'error' );
            return;
        }
        
        // Verify product is still purchasable
        $product = wc_get_product( $product_id );
        if ( ! $product || ! $product->is_purchasable() ) {
            wc_add_notice( __( 'The selected registration product is no longer available.', 'wc-paid-membership-register' ), 'error' );
            return;
        }
        
        // Generate unique token for this registration attempt
        $token = wp_generate_password( 32, false );
        
        // Store registration data securely in transient (1 hour expiry)
        $registration_data = array(
            'token'        => $token,
            'username'     => $username,
            'email'        => $email,
            'password'     => $password,
            'first_name'   => $first_name,
            'last_name'    => $last_name,
            'product_id'   => $product_id,
            'timestamp'    => time(),
        );
        
        set_transient( self::TRANSIENT_REG_DATA . $token, $registration_data, HOUR_IN_SECONDS );
        
        // Also store in session as backup
        if ( WC()->session ) {
            WC()->session->set( self::SESSION_TOKEN, $token );
        }
        
        // Clear cart and add registration product
        if ( WC()->cart ) {
            WC()->cart->empty_cart();
            WC()->cart->add_to_cart( $product_id );
            
            // Add custom cart item data to show registration info
            foreach ( WC()->cart->get_cart() as $cart_item_key => $item ) {
                if ( $item['product_id'] == $product_id ) {
                    WC()->cart->cart_contents[ $cart_item_key ]['wcpmr_registration_token'] = $token;
                    WC()->cart->cart_contents[ $cart_item_key ]['wcpmr_registration_email'] = $email;
                }
            }
        }
        
        // Redirect to checkout IMMEDIATELY - prevents user creation
        $checkout_url = wc_get_checkout_url();
        $checkout_url = add_query_arg( 'wcpmr_token', $token, $checkout_url );
        
        wp_safe_redirect( $checkout_url );
        exit;
    }

    /**
     * Block default WooCommerce registration completely
     */
    public function block_default_registration( $username, $email, $validation_errors ) {
        // Always return an error to prevent user creation at this stage
        // The actual user will be created after payment
        if ( ! $validation_errors instanceof WP_Error ) {
            $validation_errors = new WP_Error();
        }
        
        $validation_errors->add(
            'payment_required',
            __( '<strong>Payment Required:</strong> Please complete your registration payment at checkout. Your account will be created automatically after successful payment.', 'wc-paid-membership-register' )
        );
        
        return $validation_errors;
    }

    /**
     * Additional safety net for registration errors
     */
    public function force_payment_error( $errors, $username, $email ) {
        if ( ! $errors instanceof WP_Error ) {
            $errors = new WP_Error();
        }
        
        // Add our blocking error if not already present
        if ( ! $errors->has_errors() ) {
            $errors->add(
                'payment_required_final',
                __( 'Registration requires payment completion. Please proceed to checkout.', 'wc-paid-membership-register' )
            );
        }
        
        return $errors;
    }

    private function determine_registration_product( $selected_plan ) {
        $plans_enabled = get_option( 'wcpmr_plans_enabled', false );
        
        // If plans enabled and valid plan selected
        if ( $plans_enabled && $selected_plan > 0 ) {
            $plan_ids = get_option( 'wcpmr_plan_products', array() );
            if ( in_array( $selected_plan, $plan_ids, true ) ) {
                return $selected_plan;
            }
        }
        
        // Fall back to default product
        $default_product = get_option( 'wcpmr_default_product', 0 );
        if ( $default_product > 0 ) {
            return $default_product;
        }
        
        return 0;
    }

    /**
     * Attach token to order for later processing
     */
    public function attach_token_to_order( $order_id ) {
        $token = '';
        
        // Try to get token from URL parameter first
        if ( isset( $_GET['wcpmr_token'] ) ) {
            $token = sanitize_text_field( wp_unslash( $_GET['wcpmr_token'] ) );
        }
        
        // Fallback to session
        if ( empty( $token ) && WC()->session ) {
            $token = WC()->session->get( self::SESSION_TOKEN );
        }
        
        if ( ! empty( $token ) ) {
            update_post_meta( $order_id, self::ORDER_META_TOKEN, sanitize_text_field( $token ) );
        }
    }

    /**
     * THE MAGIC: Create user ONLY after successful payment
     */
    public function create_user_after_payment( $order_id ) {
        $order = wc_get_order( $order_id );
        
        if ( ! $order ) {
            return;
        }
        
        // Prevent duplicate processing
        $already_processed = get_post_meta( $order_id, '_wcpmr_user_created', true );
        if ( $already_processed ) {
            return;
        }
        
        // Get registration token from order
        $token = get_post_meta( $order_id, self::ORDER_META_TOKEN, true );
        
        if ( empty( $token ) ) {
            // Not a registration order
            return;
        }
        
        // Retrieve registration data from transient
        $reg_data = get_transient( self::TRANSIENT_REG_DATA . $token );
        
        if ( ! $reg_data || ! is_array( $reg_data ) ) {
            $order->add_order_note( __( '⚠️ Registration data expired or not found. User account could not be created. Please contact support.', 'wc-paid-membership-register' ) );
            return;
        }
        
        // Final validation: check if user already exists
        if ( username_exists( $reg_data['username'] ) ) {
            $order->add_order_note( sprintf( __( 'Username "%s" already exists. Account not created.', 'wc-paid-membership-register' ), $reg_data['username'] ) );
            delete_transient( self::TRANSIENT_REG_DATA . $token );
            return;
        }
        
        if ( email_exists( $reg_data['email'] ) ) {
            $order->add_order_note( sprintf( __( 'Email "%s" is already registered. Account not created.', 'wc-paid-membership-register' ), $reg_data['email'] ) );
            delete_transient( self::TRANSIENT_REG_DATA . $token );
            return;
        }
        
        // CREATE THE USER ACCOUNT NOW!
        $user_id = wc_create_new_customer(
            $reg_data['email'],
            $reg_data['username'],
            $reg_data['password']
        );
        
        if ( is_wp_error( $user_id ) ) {
            $order->add_order_note( sprintf( 
                __( '❌ Failed to create user account: %s', 'wc-paid-membership-register' ),
                $user_id->get_error_message()
            ) );
            return;
        }
        
        // Update user metadata
        if ( ! empty( $reg_data['first_name'] ) ) {
            update_user_meta( $user_id, 'first_name', $reg_data['first_name'] );
        }
        
        if ( ! empty( $reg_data['last_name'] ) ) {
            update_user_meta( $user_id, 'last_name', $reg_data['last_name'] );
        }
        
        // Link order to customer
        $order->set_customer_id( $user_id );
        $order->save();
        
        // Mark as processed to prevent duplicates
        update_post_meta( $order_id, '_wcpmr_user_created', $user_id );
        update_post_meta( $order_id, '_wcpmr_registered_at', current_time( 'mysql' ) );
        
        // Clean up transient
        delete_transient( self::TRANSIENT_REG_DATA . $token );
        
        // Send welcome email to user
        wp_new_user_notification( $user_id, null, 'both' );
        
        // Add success note to order
        $order->add_order_note( sprintf( 
            __( '✅ User account created successfully! Username: %s, User ID: %d', 'wc-paid-membership-register' ),
            $reg_data['username'],
            $user_id
        ) );
        
        // Optional: Add meta to user indicating they came from paid registration
        update_user_meta( $user_id, '_wcpmr_paid_registration', true );
        update_user_meta( $user_id, '_wcpmr_registration_order_id', $order_id );
    }

    /**
     * Show registration info in cart
     */
    public function show_registration_info_in_cart( $item_data, $cart_item ) {
        if ( isset( $cart_item['wcpmr_registration_email'] ) ) {
            $item_data[] = array(
                'name'  => __( 'Registering Email', 'wc-paid-membership-register' ),
                'value' => esc_html( $cart_item['wcpmr_registration_email'] ),
            );
        }
        
        return $item_data;
    }

    /**
     * Cleanup failed registrations
     */
    public function cleanup_failed_registration( $order_id ) {
        $token = get_post_meta( $order_id, self::ORDER_META_TOKEN, true );
        
        if ( ! empty( $token ) ) {
            delete_transient( self::TRANSIENT_REG_DATA . $token );
            
            $order = wc_get_order( $order_id );
            if ( $order ) {
                $order->add_order_note( __( 'Registration cancelled/refunded. Pending registration data cleared.', 'wc-paid-membership-register' ) );
            }
        }
    }
}

// Initialize the plugin
function wcpmr_init_plugin() {
    return WC_Paid_Membership_Register::get_instance();
}

add_action( 'plugins_loaded', 'wcpmr_init_plugin' );
