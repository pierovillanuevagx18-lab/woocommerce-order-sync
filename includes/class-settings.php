<?php
/**
 * WooCommerce > Order Sync.
 *
 * @package OrderSync
 */

declare( strict_types=1 );

namespace OrderSync;

defined( 'ABSPATH' ) || exit;

class Settings {

	public const URL    = 'order_sync_url';
	public const SECRET = 'order_sync_secret';
	private const PAGE  = 'order-sync';

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_init', array( $this, 'add_settings' ) );
		// options.php asks for manage_options unless this says otherwise.
		add_filter( 'option_page_capability_' . self::PAGE, static fn (): string => 'manage_woocommerce' );
	}

	public function add_page(): void {
		add_submenu_page(
			'woocommerce',
			__( 'Order Sync', 'order-sync' ),
			__( 'Order Sync', 'order-sync' ),
			'manage_woocommerce',
			self::PAGE,
			array( $this, 'render' )
		);
	}

	public function add_settings(): void {
		register_setting( self::PAGE, self::URL, array( 'sanitize_callback' => array( $this, 'clean_url' ) ) );
		register_setting(
			self::PAGE,
			self::SECRET,
			array(
				'sanitize_callback' => array( $this, 'clean_secret' ),
				'autoload'          => false,
			)
		);
	}

	public function clean_url( mixed $value ): string {
		$url = esc_url_raw( trim( (string) $value ), array( 'https' ) );
		if ( '' === $url && '' !== trim( (string) $value ) ) {
			add_settings_error( self::URL, 'https', __( 'The address must start with https://.', 'order-sync' ) );
			return (string) get_option( self::URL, '' );
		}
		return $url;
	}

	/** The form never shows the secret, so an empty field means "keep it". */
	public function clean_secret( mixed $value ): string {
		$value = trim( (string) $value );
		return '' === $value ? (string) get_option( self::SECRET, '' ) : $value;
	}

	public function render(): void {
		$saved = '' !== (string) get_option( self::SECRET, '' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Order Sync', 'order-sync' ); ?></h1>
			<?php settings_errors(); ?>
			<form method="post" action="options.php">
				<?php settings_fields( self::PAGE ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="order-sync-url"><?php esc_html_e( 'API address', 'order-sync' ); ?></label></th>
						<td><input type="url" class="regular-text" id="order-sync-url" name="<?php echo esc_attr( self::URL ); ?>" value="<?php echo esc_attr( (string) get_option( self::URL, '' ) ); ?>" placeholder="https://"></td>
					</tr>
					<tr>
						<th scope="row"><label for="order-sync-secret"><?php esc_html_e( 'Signing secret', 'order-sync' ); ?></label></th>
						<td>
							<input type="password" class="regular-text" id="order-sync-secret" name="<?php echo esc_attr( self::SECRET ); ?>" autocomplete="new-password">
							<p class="description"><?php echo esc_html( $saved ? __( 'A secret is saved. Leave this empty to keep it.', 'order-sync' ) : __( 'The API uses it to check that orders come from this shop.', 'order-sync' ) ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}
