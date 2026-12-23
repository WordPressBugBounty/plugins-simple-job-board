<?php
/**
 * Divi Theme Compatibility
 *
 * Loaded only when the Divi theme (or a Divi child theme) is active.
 *
 * @link       https://wordpress.org/plugins/simple-job-board
 * @since      2.14.7
 *
 * @package    Simple_Job_Board
 * @subpackage Simple_Job_Board/includes/compat
 * @author     PressTigers <support@presstigers.com>
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

if ( ! class_exists( 'Simple_Job_Board_Divi_Compat' ) ) {

	class Simple_Job_Board_Divi_Compat {

		/**
		 * Saved `$wp_query->in_the_loop` state stack while Divi Theme Builder renders Post Content.
		 *
		 * @var bool[]
		 */
		private $in_the_loop_stack = array();

		/**
		 * Tracks whether a temporary `the_content` callback was attached for `sjb-layout` mode.
		 *
		 * @var bool[]
		 */
		private $added_content_filter_stack = array();

		/**
		 * Tracks nesting depth inside SJB's `content-single-job-listing.php` template.
		 *
		 * @var int
		 */
		private $listing_template_depth = 0;

		/**
		 * Job post IDs whose SJB single listing template has already rendered in this request.
		 *
		 * @var array<int, bool>
		 */
		private $rendered_listing_posts = array();

		/**
		 * Initialize Divi compatibility hooks.
		 */
		public function __construct() {
			add_action( 'et_theme_builder_before_render_post_content', array( $this, 'before_render_post_content' ) );
			add_action( 'et_theme_builder_after_render_post_content', array( $this, 'after_render_post_content' ) );
			add_filter( 'is_sjb', array( $this, 'maybe_enable_sjb_in_theme_builder' ) );
			add_action( 'sjb_single_job_listing_start', array( $this, 'track_sjb_listing_template_start' ), 1 );
			add_filter( 'sjb_single_job_listing_template', array( $this, 'track_sjb_listing_template_end' ), 999 );
			add_filter( 'the_content', array( $this, 'fallback_unhandled_divi_job_details' ), 12 );
			add_filter( 'et_builder_render_layout', array( $this, 'fallback_unhandled_divi_job_details' ), 12 );
			add_filter( 'divi_shortcode_module_rendered_content', array( $this, 'fallback_unhandled_divi_job_details' ), 12 );
		}

		/**
		 * Ensure `$wp_query->in_the_loop` is true and SJB content renders inside Divi Theme Builder's
		 * Post Content module on single `jobpost` pages.
		 *
		 * @return void
		 */
		public function before_render_post_content() {
			if ( ( function_exists( 'et_core_is_fb_enabled' ) && et_core_is_fb_enabled() ) || ! is_singular( 'jobpost' ) ) {
				return;
			}

			global $wp_query;

			$this->in_the_loop_stack[] = (bool) $wp_query->in_the_loop;
			$wp_query->in_the_loop     = true;

			$added_filter = false;
			if ( ! $this->has_sjb_job_content_filter() ) {
				add_filter( 'the_content', array( $this, 'render_sjb_job_content' ) );
				$added_filter = true;
			}

			$this->added_content_filter_stack[] = $added_filter;
		}

		/**
		 * Restore `$wp_query->in_the_loop` and detach any temporary fallback `the_content` filter
		 * after Divi Theme Builder finishes rendering Post Content.
		 *
		 * @return void
		 */
		public function after_render_post_content() {
			if ( empty( $this->in_the_loop_stack ) ) {
				return;
			}

			global $wp_query;

			$wp_query->in_the_loop = (bool) array_pop( $this->in_the_loop_stack );
			$added_filter          = (bool) array_pop( $this->added_content_filter_stack );

			if ( $added_filter ) {
				remove_filter( 'the_content', array( $this, 'render_sjb_job_content' ) );
			}
		}

		/**
		 * Fallback `the_content` callback when SJB is configured to `sjb-layout` (which hooks
		 * `single_template`) and Divi Theme Builder overrides the template via `template_include`.
		 *
		 * @param string $content Post content.
		 * @return string
		 */
		public function render_sjb_job_content( $content ) {
			global $post;

			if (
				! is_singular( 'jobpost' )
				|| ! in_the_loop()
				|| ! ( $post instanceof WP_Post )
				|| 'jobpost' !== $post->post_type
				|| ! function_exists( 'get_simple_job_board_template_part' )
			) {
				return $content;
			}

			if (
				has_shortcode( $post->post_content, 'vc_row' )
				|| has_shortcode( $post->post_content, 'vc_column' )
				|| ( defined( 'WPB_VC_VERSION' ) && isset( $_GET['vc_editable'] ) && 'true' === $_GET['vc_editable'] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			) {
				return $content;
			}

			remove_filter( 'the_content', array( $this, 'render_sjb_job_content' ) );

			ob_start();
			do_action( 'sjb_enqueue_scripts' );
			do_action( 'sjb_single_job_content_start' );
			get_simple_job_board_template_part( 'content-single', 'job-listing' );
			do_action( 'sjb_single_job_content_end' );
			$content = ob_get_clean();

			add_filter( 'the_content', array( $this, 'render_sjb_job_content' ) );

			return apply_filters( 'simple_job_board_single_job_content', $content, $post );
		}

		/**
		 * Ensure `is_sjb()` returns true when an active Divi Theme Builder layout embeds an SJB shortcode or block.
		 *
		 * @param bool $is_sjb Whether current request is an SJB context.
		 * @return bool
		 */
		public function maybe_enable_sjb_in_theme_builder( $is_sjb ) {
			if ( $is_sjb || ! function_exists( 'et_theme_builder_get_template_layouts' ) ) {
				return $is_sjb;
			}

			$layouts = et_theme_builder_get_template_layouts();
			if ( empty( $layouts ) ) {
				return $is_sjb;
			}

			$layout_types = array();
			if ( defined( 'ET_THEME_BUILDER_HEADER_LAYOUT_POST_TYPE' ) ) {
				$layout_types[] = ET_THEME_BUILDER_HEADER_LAYOUT_POST_TYPE;
			}
			if ( defined( 'ET_THEME_BUILDER_BODY_LAYOUT_POST_TYPE' ) ) {
				$layout_types[] = ET_THEME_BUILDER_BODY_LAYOUT_POST_TYPE;
			}
			if ( defined( 'ET_THEME_BUILDER_FOOTER_LAYOUT_POST_TYPE' ) ) {
				$layout_types[] = ET_THEME_BUILDER_FOOTER_LAYOUT_POST_TYPE;
			}

			$signatures = array(
				'[jobpost',
				'[job_details',
				'[sjbdivi_job_details',
				'[frontend_signup',
				'[frontend_login',
				'[frontend_dashboard',
				'[frontend_jobpost',
				'sjb-block',
				'simple-job-board',
			);

			foreach ( $layout_types as $layout_type ) {
				if ( empty( $layouts[ $layout_type ]['override'] ) || empty( $layouts[ $layout_type ]['enabled'] ) || empty( $layouts[ $layout_type ]['id'] ) ) {
					continue;
				}

				$layout_post = get_post( (int) $layouts[ $layout_type ]['id'] );
				if ( ! $layout_post || empty( $layout_post->post_content ) ) {
					continue;
				}

				foreach ( $signatures as $signature ) {
					if ( false !== strpos( $layout_post->post_content, $signature ) ) {
						return true;
					}
				}
			}

			return $is_sjb;
		}

		/**
		 * Check whether `Simple_Job_Board_Post_Type_Jobpost::job_content` is already hooked to `the_content`.
		 *
		 * @return bool
		 */
		private function has_sjb_job_content_filter() {
			global $wp_filter;

			if ( empty( $wp_filter['the_content'] ) || ! isset( $wp_filter['the_content']->callbacks ) ) {
				return false;
			}

			foreach ( $wp_filter['the_content']->callbacks as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					if (
						is_array( $callback['function'] )
						&& isset( $callback['function'][0], $callback['function'][1] )
						&& is_object( $callback['function'][0] )
						&& 'Simple_Job_Board_Post_Type_Jobpost' === get_class( $callback['function'][0] )
						&& 'job_content' === $callback['function'][1]
					) {
						return true;
					}
				}
			}

			return false;
		}

		/**
		 * Track entry into `content-single-job-listing.php` so inner `[sjbdivi_job_details]`
		 * shortcodes do not duplicate sections when the Divi add-on is inactive.
		 *
		 * @return void
		 */
		public function track_sjb_listing_template_start() {
			$this->listing_template_depth++;

			$post_id = function_exists( 'get_the_ID' ) ? get_the_ID() : 0;
			if ( $post_id ) {
				$this->rendered_listing_posts[ (int) $post_id ] = true;
			}
		}

		/**
		 * Track exit from `content-single-job-listing.php`.
		 *
		 * @param string $html Rendered listing HTML.
		 * @return string
		 */
		public function track_sjb_listing_template_end( $html ) {
			if ( $this->listing_template_depth > 0 ) {
				$this->listing_template_depth--;
			}

			return $html;
		}

		/**
		 * Provide a safe fallback when content contains unhandled `[sjbdivi_job_details]`
		 * shortcodes (for example, when the separate SJB Divi Builder add-on is inactive).
		 *
		 * If the SJB Divi Builder add-on IS active and registers a real shortcode handler,
		 * `do_shortcode()` has already rendered it before priority 12, and
		 * `has_active_divi_job_details_shortcode()` also ensures this method stays a no-op.
		 *
		 * @param string $content Rendered post or Theme Builder layout content.
		 * @return string
		 */
		public function fallback_unhandled_divi_job_details( $content ) {
			if ( ! is_string( $content ) || false === strpos( $content, '[sjbdivi_job_details' ) ) {
				return $content;
			}

			if (
				( function_exists( 'is_admin' ) && is_admin() )
				|| ( defined( 'REST_REQUEST' ) && REST_REQUEST )
				|| ( function_exists( 'et_core_is_fb_enabled' ) && et_core_is_fb_enabled() )
				|| $this->has_active_divi_job_details_shortcode()
			) {
				return $content;
			}

			$updated = preg_replace_callback(
				'~\[sjbdivi_job_details(?P<atts>\s[^\]]*)?\](?:[\s\S]*?\[/sjbdivi_job_details\])?~i',
				array( $this, 'render_fallback_divi_job_details_match' ),
				$content
			);

			if ( null === $updated ) {
				return $content;
			}

			// Clean up empty paragraphs/linebreaks left when redundant tags are stripped.
			$updated = preg_replace( '~<p>\s*(?:<br\s*/?>\s*)*</p>~i', '', $updated );
			// Avoid `<p><div class="sjb-page">...` if wpautop wrapped the fallback block.
			$updated = preg_replace(
				'~<p>\s*(<div class="sjb-page">[\s\S]*?<!-- /sjb-divi-fallback -->)\s*</p>~i',
				'$1',
				$updated
			);

			return null === $updated ? $content : $updated;
		}

		/**
		 * Render or strip a single unmatched `[sjbdivi_job_details]` shortcode instance.
		 *
		 * @param array $matches Regex match array.
		 * @return string
		 */
		private function render_fallback_divi_job_details_match( $matches ) {
			$atts        = $this->parse_divi_shortcode_atts( isset( $matches['atts'] ) ? $matches['atts'] : '' );
			$target_post = $this->resolve_target_jobpost( $atts );

			// If we are inside SJB's own single-job template, or SJB already rendered this job's
			// standard sections in `[et_pb_post_content]`, strip the stale shortcode cleanly so
			// it neither leaks as raw text nor duplicates meta/features/form.
			if (
				$this->listing_template_depth > 0
				|| ! $target_post
				|| ( empty( $atts['job_id'] ) && ! empty( $this->rendered_listing_posts[ (int) $target_post->ID ] ) )
			) {
				return '';
			}

			$show_meta     = $this->parse_divi_toggle_bool( isset( $atts['show_job_meta'] ) ? $atts['show_job_meta'] : null, true );
			$show_features = $this->parse_divi_toggle_bool( isset( $atts['show_job_features'] ) ? $atts['show_job_features'] : null, true );
			$show_form     = $this->parse_divi_toggle_bool( isset( $atts['show_job_form'] ) ? $atts['show_job_form'] : null, true );

			if ( ! $show_meta && ! $show_features && ! $show_form ) {
				return '';
			}

			$jobpost_layout_option = get_option( 'job_post_layout_settings' );
			$job_class             = ( 'job_post_layout_version_two' === $jobpost_layout_option ) ? 'v2' : 'v1';

			global $post;
			$original_post = $post;
			$switched_post = ( ! ( $post instanceof WP_Post ) || (int) $post->ID !== (int) $target_post->ID );

			if ( $switched_post ) {
				$post = $target_post;
				if ( function_exists( 'setup_postdata' ) ) {
					setup_postdata( $post );
				}
			}

			ob_start();
			do_action( 'sjb_enqueue_scripts' );
			do_action( 'sjb_single_job_content_start' );
			?>
			<div class="sjb-page">
				<div class="sjb-detail sjb-<?php echo esc_attr( $job_class ); ?>">
					<div class="list-data">
						<div class="<?php echo esc_attr( $job_class ); ?>">
							<?php
							if ( $show_meta && function_exists( 'sjb_job_listing_meta_display' ) ) {
								sjb_job_listing_meta_display();
							}

							$is_password_protected = function_exists( 'post_password_required' ) && post_password_required( $target_post );
							if ( ! $is_password_protected ) {
								if ( $show_features && function_exists( 'sjb_job_listing_features' ) ) {
									sjb_job_listing_features();
								}

								if ( $show_form && function_exists( 'sjb_job_listing_application_form' ) ) {
									sjb_job_listing_application_form();
								}
							}
							?>
						</div>
					</div>
					<div class="clearfix"></div>
				</div>
			</div><!-- /sjb-divi-fallback -->
			<?php
			do_action( 'sjb_single_job_content_end' );
			$html = ob_get_clean();

			if ( $switched_post ) {
				$post = $original_post;
				if ( function_exists( 'wp_reset_postdata' ) ) {
					wp_reset_postdata();
				}
			}

			return (string) $html;
		}

		/**
		 * Determine whether an active SJB Divi add-on has registered a real shortcode handler.
		 *
		 * Ignores Divi's `__return_empty_string` lazy placeholder left for stale cached slugs.
		 *
		 * @return bool
		 */
		private function has_active_divi_job_details_shortcode() {
			global $shortcode_tags;

			if ( empty( $shortcode_tags['sjbdivi_job_details'] ) ) {
				return false;
			}

			return '__return_empty_string' !== $shortcode_tags['sjbdivi_job_details'];
		}

		/**
		 * Parse `[sjbdivi_job_details]` shortcode attributes after `wptexturize()` has run.
		 *
		 * @param string $raw_atts Raw attribute string.
		 * @return array<string, string>
		 */
		private function parse_divi_shortcode_atts( $raw_atts ) {
			$raw_atts = trim( (string) $raw_atts );
			if ( '' === $raw_atts ) {
				return array();
			}

			$raw_atts = html_entity_decode( $raw_atts, ENT_QUOTES, 'UTF-8' );
			$raw_atts = str_replace(
				array( "\xE2\x80\x9C", "\xE2\x80\x9D", "\xE2\x80\xB3", "\xE2\x80\x98", "\xE2\x80\x99", "\xE2\x80\xB2" ),
				array( '"', '"', '"', "'", "'", "'" ),
				$raw_atts
			);

			$parsed = function_exists( 'shortcode_parse_atts' ) ? shortcode_parse_atts( $raw_atts ) : array();
			return is_array( $parsed ) ? $parsed : array();
		}

		/**
		 * Convert a Divi toggle string (`on`/`off`/`yes`/`no`) to boolean.
		 *
		 * @param mixed $value   Attribute value.
		 * @param bool  $default Default when empty or unset.
		 * @return bool
		 */
		private function parse_divi_toggle_bool( $value, $default = true ) {
			if ( null === $value || '' === $value ) {
				return $default;
			}

			$normalized = strtolower( trim( (string) $value ) );
			if ( in_array( $normalized, array( 'off', 'no', 'false', '0' ), true ) ) {
				return false;
			}

			if ( in_array( $normalized, array( 'on', 'yes', 'true', '1' ), true ) ) {
				return true;
			}

			return $default;
		}

		/**
		 * Resolve the target `jobpost` for `[sjbdivi_job_details]` even inside Divi Theme Builder
		 * layouts where `$post` temporarily holds the `et_body_layout` CPT.
		 *
		 * @param array<string, string> $atts Parsed shortcode attributes.
		 * @return WP_Post|null
		 */
		private function resolve_target_jobpost( $atts ) {
			if ( ! empty( $atts['job_id'] ) ) {
				$job_post = get_post( (int) $atts['job_id'] );
				return ( $job_post instanceof WP_Post && 'jobpost' === $job_post->post_type ) ? $job_post : null;
			}

			global $post;
			if ( $post instanceof WP_Post && 'jobpost' === $post->post_type ) {
				return $post;
			}

			if ( class_exists( 'ET_Post_Stack' ) ) {
				$main_post = ET_Post_Stack::get_main_post();
				if ( $main_post instanceof WP_Post && 'jobpost' === $main_post->post_type ) {
					return $main_post;
				}
			}

			if ( function_exists( 'get_queried_object' ) ) {
				$queried = get_queried_object();
				if ( $queried instanceof WP_Post && 'jobpost' === $queried->post_type ) {
					return $queried;
				}
			}

			return null;
		}
	}

	new Simple_Job_Board_Divi_Compat();
}

