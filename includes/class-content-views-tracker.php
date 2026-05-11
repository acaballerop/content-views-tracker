<?php
/**
 * Main plugin class.
 *
 * @package ContentViewsTracker
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Main plugin runtime.
 */
class Content_Views_Tracker {

	const OPTION_KEY       = 'cvt_settings';
	const META_KEY         = '_cvt_view_count';
	const MENU_SLUG        = 'content-views-tracker';
	const APPEARANCE_SLUG  = 'content-views-tracker-appearance';
	const COOKIE_PREFIX    = 'cvt_viewed_';
	const HISTORY_DAYS     = 30;
	const MAX_CHART_POSTS  = 5;
	const DEFAULT_RANGE    = 30;
	const SAMPLE_COUNT     = 1287;

	/**
	 * Current settings.
	 *
	 * @var array<string,mixed>
	 */
	protected $settings = array();

	/**
	 * Get default settings.
	 *
	 * @return array<string,mixed>
	 */
	public static function get_default_settings() {
		return array(
			'tracked_post_types' => array( 'post' ),
			'unique_window'      => 30,
			'count_logged_in'    => 0,
			'label'              => __( 'Views', 'content-views-tracker' ),
			'icon_url'           => '',
			'display_elements'   => array( 'icon', 'label', 'count' ),
			'custom_css'         => '',
		);
	}

	/**
	 * Constructor.
	 */
	public function __construct() {
		$settings = get_option( self::OPTION_KEY, array() );

		if ( empty( $settings ) || ! is_array( $settings ) ) {
			$settings = get_option( 'pvc_settings', array() );
		}

		if ( empty( $settings ) || ! is_array( $settings ) ) {
			$settings = get_option( 'post_view_counter_settings', array() );
		}

		$defaults = self::get_default_settings();
		$settings = wp_parse_args( is_array( $settings ) ? $settings : array(), $defaults );

		if ( empty( $settings['display_elements'] ) || ! is_array( $settings['display_elements'] ) ) {
			$settings['display_elements'] = $this->migrate_display_order_to_elements( $settings['display_order'] ?? '' );
		}

		$settings['display_elements'] = $this->sanitize_display_elements( $settings['display_elements'] );
		$this->settings               = $settings;
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function run() {
		add_action( 'init', array( $this, 'register_shortcode' ) );
		add_action( 'template_redirect', array( $this, 'maybe_track_view' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_menu', array( $this, 'register_admin_page' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_frontend_assets' ) );
		add_filter( 'plugin_action_links_' . CVT_BASENAME, array( $this, 'add_settings_link' ) );
		add_action( 'plugins_loaded', array( $this, 'maybe_upgrade' ) );
	}

	/**
	 * Ensure tables exist after updates.
	 *
	 * @return void
	 */
	public function maybe_upgrade() {
		CVT_Installer::create_tables();
	}

	/**
	 * Add settings shortcut on plugins screen.
	 *
	 * @param string[] $links Existing links.
	 * @return string[]
	 */
	public function add_settings_link( $links ) {
		array_unshift(
			$links,
			sprintf(
				'<a href="%s">%s</a>',
				esc_url( admin_url( 'admin.php?page=' . self::MENU_SLUG ) ),
				esc_html__( 'Open', 'content-views-tracker' )
			)
		);

		return $links;
	}

	/**
	 * Register plugin settings.
	 *
	 * @return void
	 */
	public function register_settings() {
		register_setting(
			'cvt_settings_group',
			self::OPTION_KEY,
			array( $this, 'sanitize_settings' )
		);
	}

	/**
	 * Sanitize settings payload.
	 *
	 * @param array<string,mixed> $input Raw settings.
	 * @return array<string,mixed>
	 */
	public function sanitize_settings( $input ) {
		$defaults          = self::get_default_settings();
		$current           = wp_parse_args( get_option( self::OPTION_KEY, array() ), $defaults );
		$settings          = $current;
		$context           = isset( $input['form_context'] ) ? sanitize_key( $input['form_context'] ) : '';
		$public_post_types = $this->get_trackable_post_types();
		$allowed_types     = array_keys( $public_post_types );

		if ( 'tracking' === $context ) {
			$tracked_types = array();

			if ( ! empty( $input['tracked_post_types'] ) && is_array( $input['tracked_post_types'] ) ) {
				$tracked_types = array_values( array_intersect( array_map( 'sanitize_key', $input['tracked_post_types'] ), $allowed_types ) );
			}

			if ( empty( $tracked_types ) ) {
				$tracked_types = $defaults['tracked_post_types'];
			}

			$settings['tracked_post_types'] = $tracked_types;
			$settings['unique_window']      = max( 0, absint( $input['unique_window'] ?? $defaults['unique_window'] ) );
			$settings['count_logged_in']    = empty( $input['count_logged_in'] ) ? 0 : 1;
		}

		if ( 'appearance' === $context ) {
			if ( ! empty( $input['reset_appearance'] ) ) {
				$settings['label']            = $defaults['label'];
				$settings['icon_url']         = '';
				$settings['display_elements'] = $defaults['display_elements'];
				$settings['custom_css']       = $this->get_default_frontend_css();

				return wp_parse_args( $settings, $defaults );
			}

			$settings['label']            = sanitize_text_field( $input['label'] ?? $defaults['label'] );
			$settings['icon_url']         = esc_url_raw( $input['icon_url'] ?? '' );
			$settings['display_elements'] = $this->sanitize_display_elements( $this->decode_display_elements_json( $input['display_elements_json'] ?? '' ) );
			$settings['custom_css']       = isset( $input['custom_css'] ) ? trim( wp_unslash( (string) $input['custom_css'] ) ) : $current['custom_css'];
		}

		return wp_parse_args( $settings, $defaults );
	}

	/**
	 * Register shortcode.
	 *
	 * @return void
	 */
	public function register_shortcode() {
		add_shortcode( 'post_views', array( $this, 'render_shortcode' ) );
		add_shortcode( 'content_views', array( $this, 'render_shortcode' ) );
	}

	/**
	 * Output shortcode.
	 *
	 * @param array<string,mixed> $atts Shortcode attributes.
	 * @return string
	 */
	public function render_shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'id'    => get_the_ID(),
				'label' => $this->settings['label'],
			),
			$atts,
			'content_views'
		);

		$post_id = absint( $atts['id'] );

		if ( ! $post_id ) {
			return '';
		}

		return $this->build_counter_markup( $this->get_post_views( $post_id ), (string) $atts['label'] );
	}

	/**
	 * Enqueue frontend styles.
	 *
	 * @return void
	 */
	public function enqueue_frontend_assets() {
		wp_register_style( 'content-views-tracker', false, array(), CVT_VERSION );
		wp_enqueue_style( 'content-views-tracker' );
		wp_add_inline_style( 'content-views-tracker', $this->get_effective_frontend_css() );
	}

	/**
	 * Maybe track the current singular view.
	 *
	 * @return void
	 */
	public function maybe_track_view() {
		if ( ! is_singular() || is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
			return;
		}

		$post_id = get_queried_object_id();

		if ( ! $post_id || ! $this->should_track_post( $post_id ) || ! $this->can_count_current_visitor() ) {
			return;
		}

		if ( $this->has_recent_view_cookie( $post_id ) ) {
			return;
		}

		$this->increment_post_views( $post_id );
		$this->set_view_cookie( $post_id );
	}

	/**
	 * Register admin pages.
	 *
	 * @return void
	 */
	public function register_admin_page() {
		add_menu_page(
			__( 'Content Views Tracker', 'content-views-tracker' ),
			__( 'Content Views Tracker', 'content-views-tracker' ),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'render_admin_page' ),
			'dashicons-chart-line',
			58
		);

		add_submenu_page(
			self::MENU_SLUG,
			__( 'Analytics', 'content-views-tracker' ),
			__( 'Analytics', 'content-views-tracker' ),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'render_admin_page' )
		);

		add_submenu_page(
			self::MENU_SLUG,
			__( 'Appearance', 'content-views-tracker' ),
			__( 'Appearance', 'content-views-tracker' ),
			'manage_options',
			self::APPEARANCE_SLUG,
			array( $this, 'render_appearance_page' )
		);
	}

	/**
	 * Enqueue admin assets.
	 *
	 * @param string $hook_suffix Current screen.
	 * @return void
	 */
	public function enqueue_admin_assets( $hook_suffix ) {
		$allowed_hooks = array(
			'toplevel_page_' . self::MENU_SLUG,
			self::MENU_SLUG . '_page_' . self::APPEARANCE_SLUG,
		);

		if ( ! in_array( $hook_suffix, $allowed_hooks, true ) ) {
			return;
		}

		wp_enqueue_media();
		wp_enqueue_style(
			'content-views-tracker-admin',
			CVT_URL . 'assets/css/admin.css',
			array(),
			CVT_VERSION
		);
		wp_enqueue_script(
			'content-views-tracker-admin',
			CVT_URL . 'assets/js/admin.js',
			array(),
			CVT_VERSION,
			true
		);

		wp_localize_script(
			'content-views-tracker-admin',
			'contentViewsTrackerAdmin',
			array(
				'title'              => __( 'Choose icon', 'content-views-tracker' ),
				'button'             => __( 'Use icon', 'content-views-tracker' ),
				'placeholder'        => __( 'No icon selected', 'content-views-tracker' ),
				'emptyChart'         => __( 'No historical data available for this content type yet.', 'content-views-tracker' ),
				'copyLabel'          => __( 'Copy shortcode', 'content-views-tracker' ),
				'copiedLabel'        => __( 'Copied', 'content-views-tracker' ),
				'shortcode'          => '[content_views]',
				'sampleCount'        => self::SAMPLE_COUNT,
				'previewBackground'  => '#ffffff',
				'defaultIconUrl'     => $this->get_default_icon_url(),
			)
		);
	}

	/**
	 * Render analytics page.
	 *
	 * @return void
	 */
	public function render_admin_page() {
		$post_types      = $this->get_trackable_post_types();
		$selected_cpt    = isset( $_GET['cpt'] ) ? sanitize_key( wp_unslash( $_GET['cpt'] ) ) : '';
		$selected_post   = isset( $_GET['post_id'] ) ? absint( $_GET['post_id'] ) : 0;
		$selected_range  = isset( $_GET['range'] ) ? absint( $_GET['range'] ) : self::DEFAULT_RANGE;
		$available_types = array_keys( $post_types );
		$allowed_ranges  = $this->get_chart_ranges();

		if ( ! $selected_cpt || ! in_array( $selected_cpt, $available_types, true ) ) {
			$selected_cpt = isset( $this->settings['tracked_post_types'][0] ) ? $this->settings['tracked_post_types'][0] : 'post';
		}

		if ( ! isset( $allowed_ranges[ $selected_range ] ) ) {
			$selected_range = self::DEFAULT_RANGE;
		}

		$available_posts = $this->get_chart_posts_for_type( $selected_cpt );

		if ( $selected_post && ! array_key_exists( $selected_post, $available_posts ) ) {
			$selected_post = 0;
		}

		$summary    = $this->get_summary_stats();
		$chart_data = $this->get_chart_data( $selected_cpt, $selected_range, $selected_post );
		?>
		<div class="wrap cvt-wrap">
			<h1><?php esc_html_e( 'Content Views Tracker', 'content-views-tracker' ); ?></h1>

			<div class="cvt-grid cvt-grid-3">
				<div class="cvt-card cvt-summary-card">
					<h2><?php esc_html_e( 'Tracked posts', 'content-views-tracker' ); ?></h2>
					<p><?php echo esc_html( number_format_i18n( $summary['tracked_posts'] ) ); ?></p>
				</div>
				<div class="cvt-card cvt-summary-card">
					<h2><?php esc_html_e( 'Total views', 'content-views-tracker' ); ?></h2>
					<p><?php echo esc_html( number_format_i18n( $summary['total_views'] ) ); ?></p>
				</div>
				<div class="cvt-card cvt-summary-card">
					<h2><?php esc_html_e( 'Views today', 'content-views-tracker' ); ?></h2>
					<p><?php echo esc_html( number_format_i18n( $summary['views_today'] ) ); ?></p>
				</div>
			</div>

			<div class="cvt-grid cvt-grid-2">
				<div class="cvt-card cvt-chart-card">
					<div class="cvt-chart-header">
						<div>
							<h2><?php esc_html_e( 'Views evolution', 'content-views-tracker' ); ?></h2>
							<p><?php esc_html_e( 'Daily views by post for the selected content type and date range.', 'content-views-tracker' ); ?></p>
						</div>
						<form method="get" class="cvt-chart-filter">
							<input type="hidden" name="page" value="<?php echo esc_attr( self::MENU_SLUG ); ?>" />
							<label for="cvt-cpt-selector" class="screen-reader-text"><?php esc_html_e( 'Content type', 'content-views-tracker' ); ?></label>
							<select id="cvt-cpt-selector" name="cpt" onchange="this.form.submit()">
								<?php foreach ( $post_types as $post_type => $object ) : ?>
									<option value="<?php echo esc_attr( $post_type ); ?>" <?php selected( $selected_cpt, $post_type ); ?>>
										<?php echo esc_html( $object->labels->singular_name ?: $object->labels->name ); ?>
									</option>
								<?php endforeach; ?>
							</select>
							<label for="cvt-range-selector" class="screen-reader-text"><?php esc_html_e( 'Date range', 'content-views-tracker' ); ?></label>
							<select id="cvt-range-selector" name="range" onchange="this.form.submit()">
								<?php foreach ( $allowed_ranges as $range_value => $range_label ) : ?>
									<option value="<?php echo esc_attr( $range_value ); ?>" <?php selected( $selected_range, $range_value ); ?>>
										<?php echo esc_html( $range_label ); ?>
									</option>
								<?php endforeach; ?>
							</select>
							<label for="cvt-post-selector" class="screen-reader-text"><?php esc_html_e( 'Post', 'content-views-tracker' ); ?></label>
							<select id="cvt-post-selector" name="post_id" onchange="this.form.submit()">
								<option value="0"><?php esc_html_e( 'Top posts', 'content-views-tracker' ); ?></option>
								<?php foreach ( $available_posts as $post_id => $post_title ) : ?>
									<option value="<?php echo esc_attr( $post_id ); ?>" <?php selected( $selected_post, $post_id ); ?>>
										<?php echo esc_html( $post_title ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</form>
					</div>
					<div class="cvt-chart-shell" data-chart="<?php echo esc_attr( wp_json_encode( $chart_data ) ); ?>">
						<canvas id="cvt-views-chart" height="280"></canvas>
						<p class="cvt-chart-empty" hidden><?php esc_html_e( 'No historical data available for this content type yet.', 'content-views-tracker' ); ?></p>
					</div>
				</div>

				<div class="cvt-card cvt-settings-card">
					<h2><?php esc_html_e( 'Tracking settings', 'content-views-tracker' ); ?></h2>
					<form method="post" action="options.php">
						<?php settings_fields( 'cvt_settings_group' ); ?>
						<input type="hidden" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[form_context]" value="tracking" />
						<table class="form-table" role="presentation">
							<tbody>
								<tr>
									<th scope="row"><?php esc_html_e( 'Tracked content types', 'content-views-tracker' ); ?></th>
									<td>
										<div class="cvt-checkbox-grid">
											<?php foreach ( $post_types as $post_type => $object ) : ?>
												<label class="cvt-checkbox-item">
													<input
														type="checkbox"
														name="<?php echo esc_attr( self::OPTION_KEY ); ?>[tracked_post_types][]"
														value="<?php echo esc_attr( $post_type ); ?>"
														<?php checked( in_array( $post_type, (array) $this->settings['tracked_post_types'], true ) ); ?>
													/>
													<span><?php echo esc_html( $object->labels->singular_name ?: $object->labels->name ); ?></span>
												</label>
											<?php endforeach; ?>
										</div>
										<p class="description"><?php esc_html_e( 'Only these content types will accumulate views.', 'content-views-tracker' ); ?></p>
									</td>
								</tr>
								<tr>
									<th scope="row"><label for="cvt-unique-window"><?php esc_html_e( 'Unique view window', 'content-views-tracker' ); ?></label></th>
									<td>
										<input id="cvt-unique-window" type="number" min="0" class="small-text" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[unique_window]" value="<?php echo esc_attr( $this->settings['unique_window'] ); ?>" />
										<span><?php esc_html_e( 'minutes', 'content-views-tracker' ); ?></span>
										<p class="description"><?php esc_html_e( 'Use 0 to count every page load.', 'content-views-tracker' ); ?></p>
									</td>
								</tr>
								<tr>
									<th scope="row"><?php esc_html_e( 'Count logged-in users', 'content-views-tracker' ); ?></th>
									<td>
										<label class="cvt-toggle">
											<input type="checkbox" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[count_logged_in]" value="1" <?php checked( ! empty( $this->settings['count_logged_in'] ) ); ?> />
											<span><?php esc_html_e( 'Include authenticated sessions in the counter.', 'content-views-tracker' ); ?></span>
										</label>
									</td>
								</tr>
							</tbody>
						</table>
						<?php submit_button(); ?>
					</form>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render appearance page.
	 *
	 * @return void
	 */
	public function render_appearance_page() {
		$preview_markup = $this->build_counter_markup( self::SAMPLE_COUNT, (string) $this->settings['label'] );
		?>
		<div class="wrap cvt-wrap">
			<h1><?php esc_html_e( 'Appearance', 'content-views-tracker' ); ?></h1>
			<div class="cvt-grid cvt-grid-2 cvt-grid-top">
				<div class="cvt-card cvt-appearance-card">
					<form method="post" action="options.php" class="cvt-appearance-form">
						<?php settings_fields( 'cvt_settings_group' ); ?>
						<input type="hidden" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[form_context]" value="appearance" />
						<input type="hidden" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[display_elements_json]" value="<?php echo esc_attr( wp_json_encode( $this->get_display_elements() ) ); ?>" class="cvt-display-elements-input" />

						<div class="cvt-section">
							<div class="cvt-section-header">
								<h2><?php esc_html_e( 'Shortcode', 'content-views-tracker' ); ?></h2>
							</div>
							<div class="cvt-shortcode-row">
								<input type="text" readonly class="regular-text code cvt-shortcode-input" value="[content_views]" />
								<button type="button" class="button cvt-copy-shortcode"><?php esc_html_e( 'Copy shortcode', 'content-views-tracker' ); ?></button>
							</div>
						</div>

						<div class="cvt-section">
							<div class="cvt-section-header">
								<h2><?php esc_html_e( 'Content', 'content-views-tracker' ); ?></h2>
							</div>
							<table class="form-table" role="presentation">
								<tbody>
									<tr>
										<th scope="row"><label for="cvt-label"><?php esc_html_e( 'Label', 'content-views-tracker' ); ?></label></th>
										<td>
											<input id="cvt-label" type="text" class="regular-text cvt-preview-label-input" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[label]" value="<?php echo esc_attr( $this->settings['label'] ); ?>" />
										</td>
									</tr>
									<tr>
										<th scope="row"><?php esc_html_e( 'Icon', 'content-views-tracker' ); ?></th>
										<td>
										<div class="cvt-media-field">
											<input type="text" class="regular-text cvt-media-input cvt-preview-icon-input" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[icon_url]" value="<?php echo esc_attr( $this->settings['icon_url'] ); ?>" />
											<button type="button" class="button cvt-media-button"><?php esc_html_e( 'Choose', 'content-views-tracker' ); ?></button>
											<button type="button" class="button cvt-media-clear"><?php esc_html_e( 'Use default', 'content-views-tracker' ); ?></button>
										</div>
										<div class="cvt-media-preview">
											<img src="<?php echo esc_url( $this->get_icon_url() ); ?>" alt="" />
										</div>
									</td>
								</tr>
								</tbody>
							</table>
						</div>

						<div class="cvt-section">
							<div class="cvt-section-header">
								<h2><?php esc_html_e( 'Layout builder', 'content-views-tracker' ); ?></h2>
								<p><?php esc_html_e( 'Drag to reorder the rendered HTML. Remove elements from the active row to hide them.', 'content-views-tracker' ); ?></p>
							</div>
							<div class="cvt-builder-group">
								<div class="cvt-builder-label"><?php esc_html_e( 'Visible in output', 'content-views-tracker' ); ?></div>
								<div class="cvt-parts-row cvt-parts-active" data-role="active">
									<?php foreach ( $this->get_display_elements() as $part ) : ?>
										<?php $this->render_part_pill( $part, true ); ?>
									<?php endforeach; ?>
								</div>
							</div>
							<div class="cvt-builder-group">
								<div class="cvt-builder-label"><?php esc_html_e( 'Available to add', 'content-views-tracker' ); ?></div>
								<div class="cvt-parts-row cvt-parts-available" data-role="available">
									<?php foreach ( array_diff( array_keys( $this->get_part_labels() ), $this->get_display_elements() ) as $part ) : ?>
										<?php $this->render_part_pill( $part, false ); ?>
									<?php endforeach; ?>
								</div>
							</div>
						</div>

						<div class="cvt-section">
							<div class="cvt-section-header">
								<h2><?php esc_html_e( 'Rendered HTML', 'content-views-tracker' ); ?></h2>
								<p><?php esc_html_e( 'This is the exact markup your CSS is styling.', 'content-views-tracker' ); ?></p>
							</div>
							<textarea readonly rows="9" class="large-text code cvt-html-output"><?php echo esc_textarea( $preview_markup ); ?></textarea>
						</div>

						<div class="cvt-section">
							<div class="cvt-section-header">
								<h2><?php esc_html_e( 'CSS editor', 'content-views-tracker' ); ?></h2>
								<p><?php esc_html_e( 'The editor starts with the CSS currently used on the frontend. Rewrite these rules directly and review the result live.', 'content-views-tracker' ); ?></p>
							</div>
							<div class="cvt-class-reference">
								<code>.content-views-tracker</code>
								<code>.content-views-tracker__icon</code>
								<code>.content-views-tracker__label</code>
								<code>.content-views-tracker__count</code>
							</div>
							<textarea id="cvt-custom-css" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[custom_css]" rows="20" class="large-text code cvt-css-editor"><?php echo esc_textarea( $this->get_effective_frontend_css() ); ?></textarea>
						</div>

						<div class="cvt-appearance-actions">
							<?php submit_button( __( 'Save appearance', 'content-views-tracker' ), 'primary', 'submit', false ); ?>
							<?php submit_button( __( 'Reset appearance', 'content-views-tracker' ), 'secondary', 'cvt_settings[reset_appearance]', false ); ?>
						</div>
					</form>
				</div>

				<div class="cvt-card cvt-preview-card">
					<div class="cvt-section-header">
						<h2><?php esc_html_e( 'Live preview', 'content-views-tracker' ); ?></h2>
						<p><?php esc_html_e( 'Changes to label, icon, layout and CSS update here while you type.', 'content-views-tracker' ); ?></p>
					</div>
					<iframe class="cvt-preview-frame" title="<?php esc_attr_e( 'Content views preview', 'content-views-tracker' ); ?>"></iframe>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render an element pill.
	 *
	 * @param string $part Part key.
	 * @param bool   $active Whether the part is active.
	 * @return void
	 */
	protected function render_part_pill( $part, $active ) {
		$labels = $this->get_part_labels();

		if ( ! isset( $labels[ $part ] ) ) {
			return;
		}
		?>
		<div class="cvt-part-pill" data-part="<?php echo esc_attr( $part ); ?>" draggable="true">
			<span class="cvt-part-pill__label"><?php echo esc_html( $labels[ $part ] ); ?></span>
			<button type="button" class="cvt-part-pill__action" aria-label="<?php echo esc_attr( $active ? __( 'Remove element', 'content-views-tracker' ) : __( 'Add element', 'content-views-tracker' ) ); ?>">
				<?php echo esc_html( $active ? 'x' : '+' ); ?>
			</button>
		</div>
		<?php
	}

	/**
	 * Build markup for output or preview.
	 *
	 * @param int    $count Count to display.
	 * @param string $label Label to display.
	 * @return string
	 */
	protected function build_counter_markup( $count, $label ) {
		$parts    = $this->get_markup_parts( $count, $label );
		$elements = $this->get_display_elements();
		$output   = '';

		foreach ( $elements as $part ) {
			if ( isset( $parts[ $part ] ) ) {
				$output .= $parts[ $part ];
			}
		}

		if ( '' === $output ) {
			return '';
		}

		return '<span class="content-views-tracker">' . $output . '</span>';
	}

	/**
	 * Get markup parts.
	 *
	 * @param int    $count Count to display.
	 * @param string $label Label to display.
	 * @return array<string,string>
	 */
	protected function get_markup_parts( $count, $label ) {
		$parts = array(
			'icon'  => '',
			'label' => sprintf(
				'<span class="content-views-tracker__label">%s</span>',
				esc_html( $label )
			),
			'count' => sprintf(
				'<span class="content-views-tracker__count">%s</span>',
				esc_html( number_format_i18n( $count ) )
			),
		);

		$icon_url = $this->get_icon_url();

		if ( ! empty( $icon_url ) ) {
			$parts['icon'] = sprintf(
				'<span class="content-views-tracker__icon"><img src="%s" alt="" /></span>',
				esc_url( $icon_url )
			);
		}

		return $parts;
	}

	/**
	 * Get total views for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return int
	 */
	public function get_post_views( $post_id ) {
		$count = (int) get_post_meta( $post_id, self::META_KEY, true );

		if ( $count > 0 ) {
			return $count;
		}

		foreach ( array( '_pvc_view_count', 'post_view_count', '_post_view_count' ) as $legacy_key ) {
			$legacy_count = (int) get_post_meta( $post_id, $legacy_key, true );

			if ( $legacy_count > 0 ) {
				update_post_meta( $post_id, self::META_KEY, $legacy_count );
				return $legacy_count;
			}
		}

		return 0;
	}

	/**
	 * Determine whether current visitor can be counted.
	 *
	 * @return bool
	 */
	protected function can_count_current_visitor() {
		if ( ! is_user_logged_in() ) {
			return true;
		}

		return ! empty( $this->settings['count_logged_in'] );
	}

	/**
	 * Determine whether a post should be tracked.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	protected function should_track_post( $post_id ) {
		$post = get_post( $post_id );

		if ( ! $post || 'publish' !== $post->post_status ) {
			return false;
		}

		return in_array( $post->post_type, (array) $this->settings['tracked_post_types'], true );
	}

	/**
	 * Check the unique view cookie.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	protected function has_recent_view_cookie( $post_id ) {
		$window = absint( $this->settings['unique_window'] );

		if ( 0 === $window ) {
			return false;
		}

		return isset( $_COOKIE[ self::COOKIE_PREFIX . $post_id ] );
	}

	/**
	 * Set the unique view cookie.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	protected function set_view_cookie( $post_id ) {
		$window = absint( $this->settings['unique_window'] );

		if ( 0 === $window || headers_sent() ) {
			return;
		}

		setcookie(
			self::COOKIE_PREFIX . $post_id,
			'1',
			time() + ( $window * MINUTE_IN_SECONDS ),
			COOKIEPATH ? COOKIEPATH : '/',
			COOKIE_DOMAIN,
			is_ssl(),
			true
		);
	}

	/**
	 * Increment total and daily views.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	protected function increment_post_views( $post_id ) {
		$total = $this->get_post_views( $post_id ) + 1;

		update_post_meta( $post_id, self::META_KEY, $total );
		$this->increment_daily_views( $post_id );
	}

	/**
	 * Increment the daily stats table.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	protected function increment_daily_views( $post_id ) {
		global $wpdb;

		$table_name = $wpdb->prefix . 'cvt_daily_views';
		$today      = current_time( 'Y-m-d' );

		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table_name} (post_id, view_date, views)
				VALUES (%d, %s, 1)
				ON DUPLICATE KEY UPDATE views = views + 1",
				$post_id,
				$today
			)
		);
	}

	/**
	 * Get trackable public post types.
	 *
	 * @return array<string,WP_Post_Type>
	 */
	protected function get_trackable_post_types() {
		return get_post_types(
			array(
				'public' => true,
			),
			'objects'
		);
	}

	/**
	 * Available chart ranges.
	 *
	 * @return array<int,string>
	 */
	protected function get_chart_ranges() {
		return array(
			7  => __( 'Last 7 days', 'content-views-tracker' ),
			30 => __( 'Last 30 days', 'content-views-tracker' ),
			90 => __( 'Last 90 days', 'content-views-tracker' ),
		);
	}

	/**
	 * Get headline summary metrics.
	 *
	 * @return array<string,int>
	 */
	protected function get_summary_stats() {
		global $wpdb;

		$post_ids = $this->get_tracked_post_ids();

		if ( empty( $post_ids ) ) {
			return array(
				'tracked_posts' => 0,
				'total_views'   => 0,
				'views_today'   => 0,
			);
		}

		$id_list    = implode( ',', array_map( 'absint', $post_ids ) );
		$table_name = $wpdb->prefix . 'cvt_daily_views';
		$today      = current_time( 'Y-m-d' );

		$total_views = 0;
		foreach ( $post_ids as $post_id ) {
			$total_views += $this->get_post_views( $post_id );
		}

		$views_today = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(views), 0)
				FROM {$table_name}
				WHERE view_date = %s
				AND post_id IN ({$id_list})",
				$today
			)
		);

		return array(
			'tracked_posts' => count( $post_ids ),
			'total_views'   => $total_views,
			'views_today'   => $views_today,
		);
	}

	/**
	 * Fetch tracked post IDs.
	 *
	 * @param string $post_type Optional post type filter.
	 * @return int[]
	 */
	protected function get_tracked_post_ids( $post_type = '' ) {
		$args = array(
			'post_type'      => $post_type ? $post_type : (array) $this->settings['tracked_post_types'],
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'orderby'        => 'date',
			'order'          => 'DESC',
		);

		return array_map( 'absint', get_posts( $args ) );
	}

	/**
	 * Build chart payload for the admin canvas.
	 *
	 * @param string $post_type Selected post type.
	 * @param int    $days Day range.
	 * @param int    $selected_post Selected post.
	 * @return array<string,mixed>
	 */
	protected function get_chart_data( $post_type, $days = self::DEFAULT_RANGE, $selected_post = 0 ) {
		global $wpdb;

		$post_ids = $this->get_tracked_post_ids( $post_type );

		if ( empty( $post_ids ) ) {
			return array(
				'labels'   => array(),
				'datasets' => array(),
			);
		}

		$days      = max( 1, absint( $days ) );
		$top_posts = $this->get_posts_for_chart( $post_type, $selected_post );

		if ( empty( $top_posts ) ) {
			return array(
				'labels'   => array(),
				'datasets' => array(),
			);
		}

		$selected_ids = wp_list_pluck( $top_posts, 'ID' );
		$start_date   = gmdate( 'Y-m-d', strtotime( '-' . ( $days - 1 ) . ' days', strtotime( current_time( 'mysql' ) ) ) );
		$labels       = array();
		$series       = array();
		$colors       = array( '#4d44e3', '#12939a', '#d97706', '#dc2626', '#2563eb' );
		$table_name   = $wpdb->prefix . 'cvt_daily_views';
		$id_list      = implode( ',', array_map( 'absint', $selected_ids ) );

		foreach ( $selected_ids as $post_id ) {
			$series[ $post_id ] = array_fill( 0, $days, 0 );
		}

		for ( $i = $days - 1; $i >= 0; $i-- ) {
			$labels[] = wp_date( 'd M', strtotime( '-' . $i . ' days', current_time( 'timestamp' ) ) );
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT post_id, view_date, views
				FROM {$table_name}
				WHERE post_id IN ({$id_list})
				AND view_date >= %s
				ORDER BY view_date ASC",
				$start_date
			),
			ARRAY_A
		);

		foreach ( $rows as $row ) {
			$offset = (int) floor( ( strtotime( current_time( 'Y-m-d' ) ) - strtotime( $row['view_date'] ) ) / DAY_IN_SECONDS );
			$index  = $days - 1 - $offset;

			if ( isset( $series[ (int) $row['post_id'] ][ $index ] ) ) {
				$series[ (int) $row['post_id'] ][ $index ] = (int) $row['views'];
			}
		}

		$datasets = array();

		foreach ( array_values( $top_posts ) as $index => $post ) {
			$datasets[] = array(
				'label' => get_the_title( $post ) ? get_the_title( $post ) : sprintf( __( 'Post #%d', 'content-views-tracker' ), $post->ID ),
				'color' => $colors[ $index % count( $colors ) ],
				'data'  => array_values( $series[ $post->ID ] ),
			);
		}

		return array(
			'labels'   => $labels,
			'datasets' => $datasets,
		);
	}

	/**
	 * Get chart candidate posts for a content type.
	 *
	 * @param string $post_type Post type.
	 * @return array<int,string>
	 */
	protected function get_chart_posts_for_type( $post_type ) {
		$posts = get_posts(
			array(
				'post_type'      => $post_type,
				'post_status'    => 'publish',
				'posts_per_page' => 100,
				'meta_key'       => self::META_KEY,
				'orderby'        => 'meta_value_num',
				'order'          => 'DESC',
			)
		);

		$options = array();

		foreach ( $posts as $post ) {
			$options[ $post->ID ] = get_the_title( $post ) ? get_the_title( $post ) : sprintf( __( 'Post #%d', 'content-views-tracker' ), $post->ID );
		}

		return $options;
	}

	/**
	 * Get posts represented in chart.
	 *
	 * @param string $post_type Post type.
	 * @param int    $selected_post Selected post ID.
	 * @return WP_Post[]
	 */
	protected function get_posts_for_chart( $post_type, $selected_post ) {
		$args = array(
			'post_type'      => $post_type,
			'post_status'    => 'publish',
			'meta_key'       => self::META_KEY,
			'orderby'        => 'meta_value_num',
			'order'          => 'DESC',
		);

		if ( $selected_post ) {
			$args['post__in']       = array( $selected_post );
			$args['posts_per_page'] = 1;
			$args['orderby']        = 'post__in';
		} else {
			$args['posts_per_page'] = self::MAX_CHART_POSTS;
		}

		return get_posts( $args );
	}

	/**
	 * Get visible display elements.
	 *
	 * @return string[]
	 */
	protected function get_display_elements() {
		return $this->sanitize_display_elements( $this->settings['display_elements'] ?? array() );
	}

	/**
	 * Allowed part labels.
	 *
	 * @return array<string,string>
	 */
	protected function get_part_labels() {
		return array(
			'icon'  => __( 'Icon', 'content-views-tracker' ),
			'label' => __( 'Label', 'content-views-tracker' ),
			'count' => __( 'Count', 'content-views-tracker' ),
		);
	}

	/**
	 * Sanitize elements array.
	 *
	 * @param array<int|string,mixed> $elements Elements to sanitize.
	 * @return string[]
	 */
	protected function sanitize_display_elements( $elements ) {
		$allowed   = array_keys( $this->get_part_labels() );
		$sanitized = array();

		foreach ( (array) $elements as $element ) {
			$element = sanitize_key( (string) $element );

			if ( in_array( $element, $allowed, true ) && ! in_array( $element, $sanitized, true ) ) {
				$sanitized[] = $element;
			}
		}

		return $sanitized;
	}

	/**
	 * Decode elements JSON.
	 *
	 * @param string $json Raw JSON.
	 * @return array<int,string>
	 */
	protected function decode_display_elements_json( $json ) {
		$decoded = json_decode( wp_unslash( (string) $json ), true );

		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * Convert legacy order setting to new element list.
	 *
	 * @param string $display_order Legacy order.
	 * @return string[]
	 */
	protected function migrate_display_order_to_elements( $display_order ) {
		$order_map = array(
			'icon_label_count' => array( 'icon', 'label', 'count' ),
			'label_count'      => array( 'label', 'count' ),
			'count_label'      => array( 'count', 'label' ),
			'icon_count_label' => array( 'icon', 'count', 'label' ),
		);

		if ( isset( $order_map[ $display_order ] ) ) {
			return $order_map[ $display_order ];
		}

		return self::get_default_settings()['display_elements'];
	}

	/**
	 * Get default CSS file contents.
	 *
	 * @return string
	 */
	protected function get_default_frontend_css() {
		$file = CVT_PATH . 'assets/css/frontend.css';

		if ( ! file_exists( $file ) ) {
			return '';
		}

		$css = file_get_contents( $file );

		return false === $css ? '' : trim( $css );
	}

	/**
	 * Get the actual frontend CSS in use.
	 *
	 * @return string
	 */
	protected function get_effective_frontend_css() {
		if ( '' !== trim( (string) $this->settings['custom_css'] ) ) {
			return (string) $this->settings['custom_css'];
		}

		return $this->get_default_frontend_css();
	}

	/**
	 * Get default icon URL.
	 *
	 * @return string
	 */
	protected function get_default_icon_url() {
		return CVT_URL . 'assets/images/eye-svgrepo-com.svg';
	}

	/**
	 * Get active icon URL.
	 *
	 * @return string
	 */
	protected function get_icon_url() {
		if ( '' !== trim( (string) $this->settings['icon_url'] ) ) {
			return (string) $this->settings['icon_url'];
		}

		return $this->get_default_icon_url();
	}
}

