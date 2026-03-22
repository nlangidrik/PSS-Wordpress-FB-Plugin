<?php
/**
 * Plugin Name: PSS Facebook Page
 * Plugin URI: https://yourwebsite.com
 * Description: Displays recent Facebook Page posts (Graph API) via shortcode [fb_top_posts]. Settings under Settings → PSS Facebook Page.
 * Version: 1.0.7
 * Author: Your Name
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: fb-top-posts
 *
 * @package FB_Top_Posts
 */

if (! defined('ABSPATH')) {
	exit;
}

define('FBTP_VERSION', '1.0.7');
define('FBTP_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('FBTP_PLUGIN_URL', plugin_dir_url(__FILE__));

/**
 * Main plugin class.
 */
class FB_Top_Posts {

	/**
	 * Singleton instance.
	 *
	 * @var FB_Top_Posts|null
	 */
	private static $instance = null;

	/**
	 * Get singleton instance.
	 *
	 * @return FB_Top_Posts
	 */
	public static function get_instance() {
		if (null === self::$instance) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		add_action('admin_menu', array($this, 'add_admin_menu'));
		add_action('admin_init', array($this, 'register_settings'));
		add_action('admin_init', array($this, 'maybe_clear_cache_from_request'));
		add_action('admin_enqueue_scripts', array($this, 'admin_styles'));

		add_shortcode('fb_top_posts', array($this, 'render_shortcode'));
	}

	/**
	 * Add options submenu under Settings.
	 */
	public function add_admin_menu() {
		add_options_page(
			__('PSS Facebook Page Settings', 'fb-top-posts'),
			__('PSS Facebook Page', 'fb-top-posts'),
			'manage_options',
			'fb-top-posts',
			array($this, 'render_settings_page')
		);
	}

	/**
	 * Register plugin options.
	 */
	public function register_settings() {
		register_setting(
			'fbtp_settings',
			'fbtp_page_id',
			array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			)
		);
		register_setting(
			'fbtp_settings',
			'fbtp_access_token',
			array(
				'type'              => 'string',
				'sanitize_callback' => array($this, 'sanitize_access_token'),
			)
		);
		register_setting(
			'fbtp_settings',
			'fbtp_cache_duration',
			array(
				'type'              => 'integer',
				'sanitize_callback' => array($this, 'sanitize_cache_duration'),
				'default'           => 3600,
			)
		);
	}

	/**
	 * Sanitize Page access token (no HTML; preserve token characters).
	 *
	 * @param string $value Raw token.
	 * @return string
	 */
	public function sanitize_access_token($value) {
		$value = is_string($value) ? $value : '';
		return trim(wp_strip_all_tags($value));
	}

	/**
	 * Clamp cache duration to 300–86400 seconds.
	 *
	 * @param mixed $value Submitted value.
	 * @return int
	 */
	public function sanitize_cache_duration($value) {
		$n = absint($value);
		if ($n < 300) {
			return 300;
		}
		if ($n > 86400) {
			return 86400;
		}
		return $n;
	}

	/**
	 * Inline admin CSS for the settings screen.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function admin_styles($hook) {
		if ($hook !== 'settings_page_fb-top-posts') {
			return;
		}

		wp_add_inline_style(
			'wp-admin',
			'
			.fbtp-settings-wrap { max-width: 800px; margin-top: 20px; }
			.fbtp-settings-wrap .form-table th { width: 200px; }
			.fbtp-settings-wrap input[type="text"],
			.fbtp-settings-wrap input[type="number"] { width: 100%; max-width: 400px; }
			.fbtp-info-box { background: #f0f6fc; border-left: 4px solid #0073aa; padding: 12px 16px; margin: 20px 0; }
			.fbtp-shortcode-box { background: #f6f7f7; padding: 10px 15px; border-radius: 4px; font-family: monospace; display: inline-block; }
		'
		);
	}

	/**
	 * Handle ?clear_cache=1 with nonce (runs early on admin_init).
	 */
	public function maybe_clear_cache_from_request() {
		if (! is_admin() || ! isset($_GET['page'], $_GET['clear_cache'], $_GET['_wpnonce'])) {
			return;
		}
		if (sanitize_text_field(wp_unslash($_GET['page'])) !== 'fb-top-posts') {
			return;
		}
		if (! current_user_can('manage_options')) {
			return;
		}
		if (! wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), 'fbtp_clear_cache')) {
			return;
		}
		if (absint($_GET['clear_cache']) !== 1) {
			return;
		}

		$this->clear_cache();
		set_transient('fbtp_admin_notice_cleared', 1, 30);
		wp_safe_redirect(
			remove_query_arg(
				array('clear_cache', '_wpnonce'),
				admin_url('options-general.php?page=fb-top-posts')
			)
		);
		exit;
	}

	/**
	 * Render settings page.
	 */
	public function render_settings_page() {
		if (! current_user_can('manage_options')) {
			return;
		}

		if (isset($_GET['settings-updated'])) {
			$this->clear_cache();
			add_settings_error(
				'fbtp_messages',
				'fbtp_message',
				__('Settings saved and cache cleared.', 'fb-top-posts'),
				'success'
			);
		}

		if (get_transient('fbtp_admin_notice_cleared')) {
			delete_transient('fbtp_admin_notice_cleared');
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('Cache cleared successfully.', 'fb-top-posts') . '</p></div>';
		}

		settings_errors('fbtp_messages');
		?>
		<div class="wrap fbtp-settings-wrap">
			<h1><?php echo esc_html(get_admin_page_title()); ?></h1>

			<div class="fbtp-info-box">
				<strong><?php esc_html_e('How to get your credentials:', 'fb-top-posts'); ?></strong>
				<ol>
					<li>
						<?php
						printf(
							/* translators: %s: Facebook Developers URL */
							wp_kses_post(__('Go to <a href="%s" target="_blank" rel="noopener noreferrer">Facebook Developers</a> and create an app.', 'fb-top-posts')),
							esc_url('https://developers.facebook.com/')
						);
						?>
					</li>
					<li><?php esc_html_e('In Graph API Explorer, select your app and Page.', 'fb-top-posts'); ?></li>
					<li><?php esc_html_e('Generate a Page Access Token with the pages_read_engagement permission.', 'fb-top-posts'); ?></li>
					<li><?php esc_html_e('Your Page ID can be found in your Facebook Page About section or URL.', 'fb-top-posts'); ?></li>
				</ol>
			</div>

			<form action="<?php echo esc_url(admin_url('options.php')); ?>" method="post">
				<?php settings_fields('fbtp_settings'); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">
							<label for="fbtp_page_id"><?php esc_html_e('Facebook Page ID', 'fb-top-posts'); ?></label>
						</th>
						<td>
							<input type="text" id="fbtp_page_id" name="fbtp_page_id" class="regular-text"
								value="<?php echo esc_attr(get_option('fbtp_page_id', '')); ?>"
								placeholder="123456789012345" autocomplete="off" />
							<p class="description"><?php esc_html_e('Your Facebook Page ID (numeric).', 'fb-top-posts'); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="fbtp_access_token"><?php esc_html_e('Page Access Token', 'fb-top-posts'); ?></label>
						</th>
						<td>
							<input type="text" id="fbtp_access_token" name="fbtp_access_token" class="regular-text"
								value="<?php echo esc_attr(get_option('fbtp_access_token', '')); ?>"
								placeholder="EAAxxxxxxxx…" autocomplete="off" />
							<p class="description"><?php esc_html_e('Your long-lived Page access token.', 'fb-top-posts'); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="fbtp_cache_duration"><?php esc_html_e('Cache duration (seconds)', 'fb-top-posts'); ?></label>
						</th>
						<td>
							<input type="number" id="fbtp_cache_duration" name="fbtp_cache_duration" class="small-text"
								value="<?php echo esc_attr((string) get_option('fbtp_cache_duration', 3600)); ?>"
								min="300" max="86400" step="1" />
							<p class="description"><?php esc_html_e('How long to cache posts. Default: 3600 (1 hour). Min 300, max 86400.', 'fb-top-posts'); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button(__('Save settings', 'fb-top-posts')); ?>
			</form>

			<hr />

			<h2><?php esc_html_e('Usage', 'fb-top-posts'); ?></h2>
			<p><?php esc_html_e('Add this shortcode to a post, page, or widget:', 'fb-top-posts'); ?></p>
			<p class="fbtp-shortcode-box"><code>[fb_top_posts]</code></p>

			<h3><?php esc_html_e('Shortcode attributes', 'fb-top-posts'); ?></h3>
			<ul>
				<li><code>[fb_top_posts count="6"]</code> — <?php esc_html_e('Number of posts (1–25, default 6).', 'fb-top-posts'); ?></li>
				<li><code>[fb_top_posts columns="3"]</code> — <?php esc_html_e('Grid columns (1–4, default 3).', 'fb-top-posts'); ?></li>
				<li><code>[fb_top_posts show_images="true"]</code> — <?php esc_html_e('Show images (true/false, default true).', 'fb-top-posts'); ?></li>
				<li><code>[fb_top_posts show_stats="false"]</code> — <?php esc_html_e('Show reaction and comment counts (default false).', 'fb-top-posts'); ?></li>
			</ul>

			<hr />

			<h2><?php esc_html_e('Clear cache', 'fb-top-posts'); ?></h2>
			<p>
				<a href="<?php echo esc_url(wp_nonce_url(admin_url('options-general.php?page=fb-top-posts&clear_cache=1'), 'fbtp_clear_cache')); ?>" class="button button-secondary">
					<?php esc_html_e('Clear posts cache', 'fb-top-posts'); ?>
				</a>
			</p>
		</div>
		<?php
	}

	/**
	 * Enqueue frontend stylesheet when shortcode runs.
	 */
	private function enqueue_frontend_styles() {
		wp_enqueue_style(
			'fbtp-styles',
			FBTP_PLUGIN_URL . 'assets/css/styles.css',
			array(),
			FBTP_VERSION
		);
	}

	/**
	 * Build transient key for a given page id and post count.
	 *
	 * @param string $page_id Page ID.
	 * @param int    $count   Limit.
	 * @return string
	 */
	private function get_cache_key($page_id, $count, $include_stats) {
		// Bump hash when API field set changes so old transients are not reused.
		return 'fbtp_posts_' . md5($page_id . '|' . $count . '|' . ( $include_stats ? 's1' : 's0' ) . '|v12');
	}

	/**
	 * Best image URL for a post (full_picture is often empty; media lives under attachments).
	 *
	 * @param array<string, mixed> $post Post payload from Graph API.
	 * @return string
	 */
	private function get_post_image_url( $post ) {
		if ( ! is_array( $post ) ) {
			return '';
		}
		if ( ! empty( $post['full_picture'] ) && is_string( $post['full_picture'] ) ) {
			return $post['full_picture'];
		}
		if ( ! empty( $post['picture'] ) && is_string( $post['picture'] ) ) {
			return $post['picture'];
		}
		if ( ! empty( $post['_fbtp_resolved_picture'] ) && is_string( $post['_fbtp_resolved_picture'] ) && $this->is_trusted_external_image_url( $post['_fbtp_resolved_picture'] ) ) {
			return $post['_fbtp_resolved_picture'];
		}
		if ( ! empty( $post['attachments']['data'] ) && is_array( $post['attachments']['data'] ) ) {
			foreach ( $post['attachments']['data'] as $att ) {
				if ( ! is_array( $att ) ) {
					continue;
				}
				$src = $this->extract_media_image_src( isset( $att['media'] ) ? $att['media'] : null );
				if ( $src !== '' ) {
					return $src;
				}
				if ( ! empty( $att['subattachments']['data'] ) && is_array( $att['subattachments']['data'] ) ) {
					foreach ( $att['subattachments']['data'] as $sub ) {
						if ( ! is_array( $sub ) ) {
							continue;
						}
						$sub_src = $this->extract_media_image_src( isset( $sub['media'] ) ? $sub['media'] : null );
						if ( $sub_src !== '' ) {
							return $sub_src;
						}
					}
				}
			}
			// Graph returns different shapes for the same attachment when fields are broader/narrower.
			$from_tree = $this->find_fb_cdn_image_url_in_node( $post['attachments'], 0 );
			if ( $from_tree !== '' ) {
				return $from_tree;
			}
		}
		return '';
	}

	/**
	 * Pull image URL from a Graph "media" object (shape varies by type).
	 *
	 * @param mixed $media Media node or array.
	 * @return string
	 */
	private function extract_media_image_src( $media ) {
		if ( ! is_array( $media ) ) {
			return '';
		}
		if ( ! empty( $media['image']['src'] ) && is_string( $media['image']['src'] ) ) {
			return $media['image']['src'];
		}
		// Some responses nest image fields differently.
		if ( ! empty( $media['source'] ) && is_string( $media['source'] ) && $this->looks_like_fb_image_url( $media['source'] ) ) {
			return $media['source'];
		}
		return $this->find_fb_cdn_image_url_in_node( $media, 0 );
	}

	/**
	 * Whether a string looks like a Facebook CDN / image URL (avoid grabbing arbitrary links).
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	private function looks_like_fb_image_url( $url ) {
		if ( ! is_string( $url ) || $url === '' ) {
			return false;
		}
		if ( ! preg_match( '#^https?://#i', $url ) ) {
			return false;
		}
		if ( preg_match( '#\.(jpg|jpeg|png|gif|webp)(\?|$)#i', $url ) ) {
			return true;
		}
		return (bool) preg_match( '#fbcdn\.net|facebook\.com/scontent|fbsbx\.com#i', $url );
	}

	/**
	 * Depth-first search for an image URL under attachments (limited depth).
	 *
	 * @param mixed $node   Array or scalar.
	 * @param int   $depth  Current depth.
	 * @return string
	 */
	private function find_fb_cdn_image_url_in_node( $node, $depth ) {
		if ( $depth > 10 ) {
			return '';
		}
		if ( is_string( $node ) && $this->looks_like_fb_image_url( $node ) ) {
			return $node;
		}
		if ( ! is_array( $node ) ) {
			return '';
		}
		$priority_keys = array( 'src', 'picture', 'uri', 'url' );
		foreach ( $priority_keys as $key ) {
			if ( ! empty( $node[ $key ] ) && is_string( $node[ $key ] ) && $this->looks_like_fb_image_url( $node[ $key ] ) ) {
				return $node[ $key ];
			}
		}
		foreach ( $node as $child ) {
			$found = $this->find_fb_cdn_image_url_in_node( $child, $depth + 1 );
			if ( $found !== '' ) {
				return $found;
			}
		}
		return '';
	}

	/**
	 * Count posts that resolve to an image URL for the card.
	 *
	 * @param array<int, mixed> $posts Post list.
	 * @return int
	 */
	private function count_posts_with_images( $posts ) {
		if ( ! is_array( $posts ) ) {
			return 0;
		}
		$n = 0;
		foreach ( $posts as $p ) {
			if ( is_array( $p ) && $this->get_post_image_url( $p ) !== '' ) {
				++$n;
			}
		}
		return $n;
	}

	/**
	 * Visible text: caption, attachment text, or story (skips useless auto story lines when empty otherwise).
	 *
	 * @param array<string, mixed> $post      Post payload.
	 * @param bool                 $use_open_graph Include _fbtp_og_* filled by enrich (default true).
	 * @return string
	 */
	private function get_post_text( $post, $use_open_graph = true ) {
		if ( ! is_array( $post ) ) {
			return '';
		}
		$message = isset( $post['message'] ) && is_string( $post['message'] ) ? trim( $post['message'] ) : '';
		if ( $message !== '' && ! $this->is_fb_unavailable_placeholder( $message ) ) {
			return $message;
		}
		if ( ! empty( $post['attachments']['data'] ) && is_array( $post['attachments']['data'] ) ) {
			foreach ( $post['attachments']['data'] as $att ) {
				if ( ! is_array( $att ) ) {
					continue;
				}
				foreach ( array( 'description', 'title', 'name' ) as $k ) {
					if ( ! empty( $att[ $k ] ) && is_string( $att[ $k ] ) ) {
						$t = trim( $att[ $k ] );
						if ( $t !== '' && ! $this->is_fb_unavailable_placeholder( $t ) ) {
							return $t;
						}
					}
				}
				if ( ! empty( $att['subattachments']['data'] ) && is_array( $att['subattachments']['data'] ) ) {
					foreach ( $att['subattachments']['data'] as $sub ) {
						if ( ! is_array( $sub ) ) {
							continue;
						}
						foreach ( array( 'description', 'title', 'name' ) as $k ) {
							if ( ! empty( $sub[ $k ] ) && is_string( $sub[ $k ] ) ) {
								$t = trim( $sub[ $k ] );
								if ( $t !== '' && ! $this->is_fb_unavailable_placeholder( $t ) ) {
									return $t;
								}
							}
						}
					}
				}
			}
		}
		$photo_cap = isset( $post['_fbtp_photo_caption'] ) && is_string( $post['_fbtp_photo_caption'] ) ? trim( $post['_fbtp_photo_caption'] ) : '';
		if ( $photo_cap !== '' && ! $this->is_fb_unavailable_placeholder( $photo_cap ) ) {
			return $photo_cap;
		}
		if ( $use_open_graph ) {
			$ogd = isset( $post['_fbtp_og_description'] ) && is_string( $post['_fbtp_og_description'] ) ? $this->sanitize_og_snippet( $post['_fbtp_og_description'] ) : '';
			if ( $ogd !== '' && ! $this->is_fb_unavailable_placeholder( $ogd ) ) {
				return $ogd;
			}
			$ogt = isset( $post['_fbtp_og_title'] ) && is_string( $post['_fbtp_og_title'] ) ? $this->sanitize_og_snippet( $post['_fbtp_og_title'] ) : '';
			if ( $ogt !== '' && ! $this->is_fb_unavailable_placeholder( $ogt ) && ! $this->is_generic_og_title( $ogt ) ) {
				return $ogt;
			}
		}
		$story = isset( $post['story'] ) && is_string( $post['story'] ) ? trim( $post['story'] ) : '';
		if ( $story !== '' && ! $this->is_generic_page_story( $story ) && ! $this->is_fb_unavailable_placeholder( $story ) ) {
			return $story;
		}
		return '';
	}

	/**
	 * Strip tags and normalize whitespace for Open Graph text fields.
	 *
	 * @param string $text Raw meta content.
	 * @return string
	 */
	private function sanitize_og_snippet( $text ) {
		if ( ! is_string( $text ) || $text === '' ) {
			return '';
		}
		$t = wp_strip_all_tags( html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ) );
		$t = trim( preg_replace( '/\s+/u', ' ', $t ) );
		if ( function_exists( 'mb_strlen' ) && mb_strlen( $t, 'UTF-8' ) > 500 ) {
			$t = mb_substr( $t, 0, 497, 'UTF-8' ) . '…';
		} elseif ( strlen( $t ) > 500 ) {
			$t = substr( $t, 0, 497 ) . '…';
		}
		return $t;
	}

	/**
	 * Skip useless og:title values (e.g. "Name — on Facebook").
	 *
	 * @param string $title OG title.
	 * @return bool
	 */
	private function is_generic_og_title( $title ) {
		if ( ! is_string( $title ) || $title === '' ) {
			return true;
		}
		return (bool) preg_match( '/\bon facebook\b/i', $title );
	}

	/**
	 * Meta often returns this copy when the API cannot expose post body (privacy, token, or deleted media).
	 *
	 * @param string $text Candidate caption.
	 * @return bool True if this should not be shown as post text.
	 */
	private function is_fb_unavailable_placeholder( $text ) {
		if ( ! is_string( $text ) || $text === '' ) {
			return false;
		}
		$t = strtolower( $text );
		// Typical Meta paragraph when Graph cannot return the real post (privacy / audience / deleted).
		if ( false !== strpos( $t, 'when this happens' ) && false !== strpos( $t, 'small group' ) ) {
			return true;
		}
		if ( false !== strpos( $t, 'owner only shared it with a small group' ) ) {
			return true;
		}
		if ( false !== strpos( $t, 'changed who can see it' ) ) {
			return true;
		}
		if ( false !== strpos( $t, 'been deleted' ) && false !== strpos( $t, 'usually because' ) ) {
			return true;
		}
		if ( false !== strpos( $t, 'this content isn\'t available' ) || false !== strpos( $t, 'this content is no longer available' ) ) {
			return true;
		}
		if ( false !== strpos( $t, 'sorry, this content isn\'t available' ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Auto-generated English story lines that carry no unique post content.
	 *
	 * @param string $story Story from Graph API.
	 * @return bool
	 */
	private function is_generic_page_story( $story ) {
		if ( ! is_string( $story ) || $story === '' ) {
			return false;
		}
		return (bool) preg_match(
			'/\bupdated their status\b|\badded (a |new )?photo\b|\badded (a |new )?video\b|\bupdated their (cover|profile) photo\b/i',
			$story
		);
	}

	/**
	 * Merge a per-post Graph node into the list payload (list calls are often missing message/media).
	 *
	 * @param array<string, mixed> $post   Original post row.
	 * @param array<string, mixed> $detail GET /{post-id} response.
	 * @return array<string, mixed>
	 */
	private function merge_post_detail( $post, $detail ) {
		if ( ! is_array( $post ) || ! is_array( $detail ) ) {
			return is_array( $post ) ? $post : array();
		}
		foreach ( array( 'message', 'story', 'full_picture', 'object_id' ) as $k ) {
			if ( ! isset( $detail[ $k ] ) || '' === $detail[ $k ] ) {
				continue;
			}
			if ( 'object_id' === $k ) {
				$oid = is_int( $detail[ $k ] ) ? (string) $detail[ $k ] : ( is_string( $detail[ $k ] ) ? trim( $detail[ $k ] ) : '' );
				if ( $oid !== '' ) {
					$post['object_id'] = $oid;
				}
				continue;
			}
			if ( ! is_string( $detail[ $k ] ) || trim( $detail[ $k ] ) === '' ) {
				continue;
			}
			if ( ( 'message' === $k || 'story' === $k ) && $this->is_fb_unavailable_placeholder( trim( $detail[ $k ] ) ) ) {
				continue;
			}
			$post[ $k ] = $detail[ $k ];
		}
		if ( ! empty( $detail['attachments'] ) && is_array( $detail['attachments'] ) ) {
			$post['attachments'] = $detail['attachments'];
		}
		return $post;
	}

	/**
	 * Hydrate posts via GET /{post-id} (batch API). List edges often omit captions and attachment media.
	 *
	 * @param array<int, array<string, mixed>> $posts         Posts from page edge.
	 * @param string                           $access_token Page token.
	 * @return array<int, array<string, mixed>>
	 */
	private function hydrate_posts_detail( $posts, $access_token ) {
		if ( ! is_array( $posts ) || $posts === array() || ! is_string( $access_token ) || $access_token === '' ) {
			return $posts;
		}

		$fields = 'object_id,message,story,full_picture,attachments{title,description,name,type,media{image{src}},subattachments{title,description,media{image{src}}}}';
		$jobs   = array();

		foreach ( $posts as $idx => $post ) {
			if ( ! is_array( $post ) || empty( $post['id'] ) || ! is_string( $post['id'] ) ) {
				continue;
			}
			$jobs[] = array(
				'i'  => (int) $idx,
				'id' => $post['id'],
			);
		}

		if ( $jobs === array() ) {
			return $posts;
		}

		$merged     = $posts;
		$chunk_size = 15;

		foreach ( array_chunk( $jobs, $chunk_size ) as $chunk ) {
			$batch = array();
			foreach ( $chunk as $job ) {
				$batch[] = array(
					'method'       => 'GET',
					'relative_url' => $job['id'] . '?fields=' . rawurlencode( $fields ),
				);
			}

			$response = wp_remote_post(
				'https://graph.facebook.com/v18.0/',
				array(
					'body'      => array(
						'access_token' => $access_token,
						'batch'        => wp_json_encode( $batch ),
					),
					'timeout'   => 45,
					'sslverify' => true,
				)
			);

			if ( is_wp_error( $response ) ) {
				$this->hydrate_jobs_sequential( $merged, $access_token, $fields, $chunk );
				continue;
			}

			$body  = wp_remote_retrieve_body( $response );
			$items = json_decode( $body, true );

			if ( ! is_array( $items ) ) {
				$this->hydrate_jobs_sequential( $merged, $access_token, $fields, $chunk );
				continue;
			}

			$n_chunk = count( $chunk );
			for ( $j = 0; $j < $n_chunk; $j++ ) {
				if ( ! isset( $chunk[ $j ] ) ) {
					continue;
				}
				$i = $chunk[ $j ]['i'];
				if ( ! isset( $merged[ $i ] ) || ! is_array( $merged[ $i ] ) ) {
					continue;
				}
				$item = isset( $items[ $j ] ) ? $items[ $j ] : null;
				if ( ! is_array( $item ) ) {
					$this->hydrate_single_job( $merged, $i, $chunk[ $j ]['id'], $access_token, $fields );
					continue;
				}
				$c = isset( $item['code'] ) ? (int) $item['code'] : 0;
				if ( $c < 200 || $c >= 300 || empty( $item['body'] ) || ! is_string( $item['body'] ) ) {
					$this->hydrate_single_job( $merged, $i, $chunk[ $j ]['id'], $access_token, $fields );
					continue;
				}
				$detail = json_decode( $item['body'], true );
				if ( ! is_array( $detail ) || isset( $detail['error'] ) ) {
					$this->hydrate_single_job( $merged, $i, $chunk[ $j ]['id'], $access_token, $fields );
					continue;
				}
				$merged[ $i ] = $this->merge_post_detail( $merged[ $i ], $detail );
			}
		}

		return $merged;
	}

	/**
	 * Merge one post by id when batch entry failed (mutates $merged by reference index).
	 *
	 * @param array<int, array<string, mixed>> $merged       Posts list.
	 * @param int                              $i            Index in $merged.
	 * @param string                           $post_id      Graph post id.
	 * @param string                           $access_token Token.
	 * @param string                           $fields       Field list.
	 */
	private function hydrate_single_job( &$merged, $i, $post_id, $access_token, $fields ) {
		if ( ! isset( $merged[ $i ] ) || ! is_array( $merged[ $i ] ) ) {
			return;
		}
		$one = $this->request_single_post_node( $post_id, $access_token, $fields );
		if ( is_array( $one ) ) {
			$merged[ $i ] = $this->merge_post_detail( $merged[ $i ], $one );
		}
	}

	/**
	 * Sequential GET for a chunk of jobs when batch HTTP fails.
	 *
	 * @param array<int, array<string, mixed>> $merged       Posts.
	 * @param string                           $access_token Token.
	 * @param string                           $fields       Fields.
	 * @param array<int, array{i:int,id:string}> $chunk    Jobs.
	 * @return array<int, array<string, mixed>>
	 */
	private function hydrate_jobs_sequential( &$merged, $access_token, $fields, $chunk ) {
		if ( ! is_array( $merged ) || ! is_array( $chunk ) ) {
			return;
		}
		foreach ( $chunk as $job ) {
			if ( ! isset( $job['i'], $job['id'] ) ) {
				continue;
			}
			$this->hydrate_single_job( $merged, $job['i'], $job['id'], $access_token, $fields );
		}
	}

	/**
	 * GET /v18.0/{post-id}?fields=...
	 *
	 * @param string $post_id      Post object id.
	 * @param string $access_token Token.
	 * @param string $fields       Fields.
	 * @return array<string, mixed>|null
	 */
	private function request_single_post_node( $post_id, $access_token, $fields ) {
		if ( ! is_string( $post_id ) || $post_id === '' || ! is_string( $access_token ) || $access_token === '' ) {
			return null;
		}
		$url = add_query_arg(
			array(
				'fields'       => $fields,
				'access_token' => $access_token,
			),
			'https://graph.facebook.com/v18.0/' . rawurlencode( $post_id )
		);
		$response = wp_remote_get(
			$url,
			array(
				'timeout'   => 25,
				'sslverify' => true,
			)
		);
		if ( is_wp_error( $response ) ) {
			return null;
		}
		$code = wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			return null;
		}
		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );
		if ( ! is_array( $data ) || isset( $data['error'] ) ) {
			return null;
		}
		return $data;
	}

	/**
	 * Resolve extra image URLs (Photo node via object_id, then og:image on permalink) when Graph omits media.
	 *
	 * @param array<int, array<string, mixed>> $posts         Posts.
	 * @param string                           $access_token Page token.
	 * @return array<int, array<string, mixed>>
	 */
	private function enrich_post_media( $posts, $access_token ) {
		if ( ! is_array( $posts ) || ! is_string( $access_token ) || $access_token === '' ) {
			return $posts;
		}
		$og_attempts_left = 6;
		foreach ( $posts as $i => $post ) {
			if ( ! is_array( $post ) ) {
				continue;
			}
			if ( $this->get_post_image_url( $post ) !== '' ) {
				continue;
			}
			$oid = isset( $post['object_id'] ) ? $post['object_id'] : '';
			$oid = is_int( $oid ) ? (string) $oid : ( is_string( $oid ) ? trim( $oid ) : '' );
			if ( $oid !== '' && preg_match( '/^[0-9]+$/', $oid ) ) {
				$photo = $this->fetch_photo_object_data( $oid, $access_token );
				if ( $photo['image'] !== '' ) {
					$posts[ $i ]['_fbtp_resolved_picture'] = $photo['image'];
				}
				if ( $photo['name'] !== '' && $this->get_post_text( $posts[ $i ], false ) === '' ) {
					$posts[ $i ]['_fbtp_photo_caption'] = $photo['name'];
				}
				if ( $photo['image'] !== '' ) {
					continue;
				}
			}
			$link = isset( $post['permalink_url'] ) && is_string( $post['permalink_url'] ) ? trim( $post['permalink_url'] ) : '';
			if ( $link !== '' && $og_attempts_left > 0 && false !== strpos( strtolower( $link ), 'facebook.com' ) ) {
				--$og_attempts_left;
				$og = $this->fetch_og_data_from_url( $link );
				if ( $og['image'] !== '' ) {
					$posts[ $i ]['_fbtp_resolved_picture'] = $og['image'];
				}
				if ( $this->get_post_text( $posts[ $i ], false ) === '' ) {
					if ( $og['description'] !== '' ) {
						$posts[ $i ]['_fbtp_og_description'] = $og['description'];
					}
					if ( $og['title'] !== '' ) {
						$posts[ $i ]['_fbtp_og_title'] = $og['title'];
					}
				}
			}
		}
		return $posts;
	}

	/**
	 * Fetch og:description / og:title for posts that still have no snippet (e.g. image came from Graph Photo, not OG).
	 *
	 * @param array<int, array<string, mixed>> $posts Posts.
	 * @return array<int, array<string, mixed>>
	 */
	private function enrich_post_open_graph_snippets( $posts ) {
		if ( ! is_array( $posts ) ) {
			return $posts;
		}
		$left = 12;
		foreach ( $posts as $i => $post ) {
			if ( ! is_array( $post ) ) {
				continue;
			}
			if ( $this->get_post_text( $post, true ) !== '' ) {
				continue;
			}
			$link = isset( $post['permalink_url'] ) && is_string( $post['permalink_url'] ) ? trim( $post['permalink_url'] ) : '';
			if ( $link === '' || $left < 1 || false === strpos( strtolower( $link ), 'facebook.com' ) ) {
				continue;
			}
			--$left;
			$og = $this->fetch_og_data_from_url( $link );
			if ( $og['description'] !== '' ) {
				$posts[ $i ]['_fbtp_og_description'] = $og['description'];
			}
			if ( $og['title'] !== '' && ( ! isset( $posts[ $i ]['_fbtp_og_title'] ) || $posts[ $i ]['_fbtp_og_title'] === '' ) ) {
				$posts[ $i ]['_fbtp_og_title'] = $og['title'];
			}
		}
		return $posts;
	}

	/**
	 * GET Photo node: largest image URL and optional name/caption.
	 *
	 * @param string $object_id    Object id from Page post.
	 * @param string $access_token Token.
	 * @return array{image:string,name:string}
	 */
	private function fetch_photo_object_data( $object_id, $access_token ) {
		$out = array(
			'image' => '',
			'name'  => '',
		);
		if ( ! is_string( $object_id ) || ! preg_match( '/^[0-9]+$/', $object_id ) ) {
			return $out;
		}
		$fields   = 'images{source,width,height},picture,name';
		$response = $this->request_single_post_node( $object_id, $access_token, $fields );
		if ( ! is_array( $response ) ) {
			return $out;
		}
		if ( ! empty( $response['name'] ) && is_string( $response['name'] ) ) {
			$out['name'] = $this->sanitize_og_snippet( $response['name'] );
		}
		if ( ! empty( $response['images']['data'] ) && is_array( $response['images']['data'] ) ) {
			$best   = '';
			$best_w = -1;
			foreach ( $response['images']['data'] as $im ) {
				if ( ! is_array( $im ) || empty( $im['source'] ) || ! is_string( $im['source'] ) ) {
					continue;
				}
				$w = isset( $im['width'] ) ? (int) $im['width'] : 0;
				if ( $w > $best_w ) {
					$best_w = $w;
					$best   = $im['source'];
				}
			}
			if ( $best !== '' && $this->is_trusted_external_image_url( $best ) ) {
				$out['image'] = $best;
				return $out;
			}
		}
		if ( ! empty( $response['picture'] ) && is_string( $response['picture'] ) && $this->is_trusted_external_image_url( $response['picture'] ) ) {
			$out['image'] = $response['picture'];
		}
		return $out;
	}

	/**
	 * HTTPS image URLs we will render (Facebook CDN, extensions).
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	private function is_trusted_external_image_url( $url ) {
		if ( ! is_string( $url ) || $url === '' ) {
			return false;
		}
		if ( ! preg_match( '#^https://#i', $url ) ) {
			return false;
		}
		return $this->looks_like_fb_image_url( $url )
			|| (bool) preg_match( '#\.(jpg|jpeg|png|gif|webp)(\?|#|$)#i', $url );
	}

	/**
	 * Parse Open Graph tags from a post URL (one HTTP request; Meta may return login HTML).
	 *
	 * @param string $url Permalink.
	 * @return array{image:string,description:string,title:string}
	 */
	private function fetch_og_data_from_url( $url ) {
		$out = array(
			'image'       => '',
			'description' => '',
			'title'       => '',
		);
		if ( ! is_string( $url ) || $url === '' ) {
			return $out;
		}
		$url = esc_url_raw( $url );
		if ( $url === '' || ! wp_http_validate_url( $url ) ) {
			return $out;
		}
		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => 8,
				'redirection' => 2,
				'user-agent'  => 'Mozilla/5.0 (compatible; WordPress; +' . home_url( '/' ) . ')',
				'headers'     => array(
					'Accept-Language' => 'en-US,en;q=0.9',
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $out;
		}
		$html = wp_remote_retrieve_body( $response );
		if ( ! is_string( $html ) || $html === '' ) {
			return $out;
		}

		$meta_pairs = array(
			'image'       => array(
				'/<meta\s+property=["\']og:image["\']\s+content=["\']([^"\']+)["\']/i',
				'/<meta\s+content=["\']([^"\']+)["\']\s+property=["\']og:image["\']/i',
			),
			'description' => array(
				'/<meta\s+property=["\']og:description["\']\s+content=["\']([^"\']+)["\']/i',
				'/<meta\s+content=["\']([^"\']+)["\']\s+property=["\']og:description["\']/i',
			),
			'title'       => array(
				'/<meta\s+property=["\']og:title["\']\s+content=["\']([^"\']+)["\']/i',
				'/<meta\s+content=["\']([^"\']+)["\']\s+property=["\']og:title["\']/i',
			),
		);

		foreach ( $meta_pairs as $key => $patterns ) {
			foreach ( $patterns as $re ) {
				if ( preg_match( $re, $html, $m ) ) {
					$raw = html_entity_decode( $m[1], ENT_QUOTES, 'UTF-8' );
					if ( 'image' === $key ) {
						$candidate = esc_url_raw( $raw );
						if ( $candidate && $this->is_trusted_external_image_url( $candidate ) ) {
							$out['image'] = $candidate;
						}
					} else {
						$clean = $this->sanitize_og_snippet( $raw );
						if ( $clean !== '' ) {
							$out[ $key ] = $clean;
						}
					}
					break;
				}
			}
		}

		return $out;
	}

	/**
	 * Fetch posts from the Graph API (cached).
	 *
	 * @param int  $count         Number of posts.
	 * @param bool $include_stats Request reaction/comment summaries (heavier API fields).
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	private function fetch_facebook_posts($count, $include_stats = false) {
		$page_id       = get_option('fbtp_page_id');
		$access_token  = get_option('fbtp_access_token');
		$cache_duration = (int) get_option('fbtp_cache_duration', 3600);

		if ($cache_duration < 300) {
			$cache_duration = 300;
		} elseif ($cache_duration > 86400) {
			$cache_duration = 86400;
		}

		if (empty($page_id) || empty($access_token)) {
			return new WP_Error(
				'missing_credentials',
				__('Facebook Page ID or access token is missing. Configure them under Settings → PSS Facebook Page.', 'fb-top-posts')
			);
		}

		$include_stats = (bool) $include_stats;
		$cache_key     = $this->get_cache_key((string) $page_id, $count, $include_stats);
		$cached_posts  = get_transient($cache_key);

		if (false !== $cached_posts && is_array($cached_posts)) {
			return $cached_posts;
		}

		$stats_suffix = $include_stats ? ',shares,reactions.summary(true),comments.summary(true)' : '';

		// Richest → safest. We try all combinations and keep the response with the most card images
		// (the first HTTP 200 is often a "thin" field set with empty full_picture and no attachment URLs).
		$field_bases = array(
			'id,message,story,created_time,permalink_url,full_picture,attachments{media{image{src}},subattachments{media{image{src}}}}',
			'id,message,story,created_time,permalink_url,full_picture,attachments{media{image{src}},subattachments}',
			'id,message,story,created_time,permalink_url,full_picture,attachments{media{image{src}}}',
			'id,message,story,created_time,permalink_url,full_picture,attachments{media}',
			'id,message,story,created_time,permalink_url,full_picture',
			'id,message,created_time,permalink_url,full_picture',
		);

		$last_error    = '';
		$best_posts    = null;
		$best_img      = -1;
		$best_priority = PHP_INT_MAX;
		$attempt       = 0;

		foreach (array('posts', 'feed') as $edge) {
			foreach ($field_bases as $base_fields) {
				$variants = array($base_fields . $stats_suffix);
				if ($include_stats && $stats_suffix !== '') {
					$variants[] = $base_fields;
				}

				foreach ($variants as $fields) {
					$this_attempt = $attempt;
					++$attempt;

					$result = $this->request_graph_page_edge((string) $page_id, $access_token, $count, $fields, $edge);
					if (is_wp_error($result)) {
						return $result;
					}

					$code = $result['code'];
					$data = $result['data'];

					if (isset($data['error']['message'])) {
						$last_error = sanitize_text_field($data['error']['message']);
						continue;
					}

					if ($code < 200 || $code >= 300) {
						if ($last_error === '' && isset($data['error']['message'])) {
							$last_error = sanitize_text_field($data['error']['message']);
						} elseif ($last_error === '') {
							$last_error = sprintf(
								/* translators: %d: HTTP status code */
								__('Facebook API returned HTTP %d.', 'fb-top-posts'),
								(int) $code
							);
						}
						continue;
					}

					if (! is_array($data) || ! isset($data['data']) || ! is_array($data['data'])) {
						continue;
					}

					$posts = $data['data'];
					$img_n = $this->count_posts_with_images($posts);

					if ($img_n > $best_img || ($img_n === $best_img && $this_attempt < $best_priority)) {
						$best_img      = $img_n;
						$best_posts    = $posts;
						$best_priority = $this_attempt;
					}

					$total = count($posts);
					if ($total > 0 && $img_n === $total) {
						$posts = $this->enrich_post_open_graph_snippets(
							$this->enrich_post_media( $this->hydrate_posts_detail( $posts, $access_token ), $access_token )
						);
						set_transient($cache_key, $posts, $cache_duration);
						return $posts;
					}
				}
			}
		}

		if ($best_posts !== null) {
			$best_posts = $this->enrich_post_open_graph_snippets(
				$this->enrich_post_media( $this->hydrate_posts_detail( $best_posts, $access_token ), $access_token )
			);
			set_transient($cache_key, $best_posts, $cache_duration);
			return $best_posts;
		}

		if ($last_error !== '') {
			return new WP_Error('api_error', $last_error);
		}

		return new WP_Error('no_data', __('No posts found.', 'fb-top-posts'));
	}

	/**
	 * GET a Page edge (posts or feed) from the Graph API.
	 *
	 * @param string $page_id      Page ID or username.
	 * @param string $access_token Token.
	 * @param int    $count        Limit.
	 * @param string $fields       Field selection string.
	 * @param string $edge         "posts" or "feed".
	 * @return array{code:int,data:array<string,mixed>}|WP_Error
	 */
	private function request_graph_page_edge($page_id, $access_token, $count, $fields, $edge) {
		$edge = ('feed' === $edge) ? 'feed' : 'posts';
		$base = sprintf(
			'https://graph.facebook.com/v18.0/%s/%s',
			rawurlencode($page_id),
			$edge
		);

		$api_url = add_query_arg(
			array(
				'fields'       => $fields,
				'limit'        => $count,
				'access_token' => $access_token,
			),
			$base
		);

		$response = wp_remote_get(
			$api_url,
			array(
				'timeout'   => 30,
				'sslverify' => true,
			)
		);

		if (is_wp_error($response)) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code($response);
		$body = wp_remote_retrieve_body($response);
		$data = json_decode($body, true);

		if (! is_array($data)) {
			$data = array();
		}

		return array(
			'code' => (int) $code,
			'data' => $data,
		);
	}

	/**
	 * Shortcode callback.
	 *
	 * @param array<string, string>|string $atts Attributes.
	 * @return string
	 */
	public function render_shortcode($atts) {
		$this->enqueue_frontend_styles();

		$atts = shortcode_atts(
			array(
				'count'        => '6',
				'columns'      => '3',
				'show_images'  => 'true',
				'show_stats'   => 'false',
			),
			$atts,
			'fb_top_posts'
		);

		$count        = min(25, max(1, absint($atts['count'])));
		$columns      = min(4, max(1, absint($atts['columns'])));
		$show_images  = filter_var($atts['show_images'], FILTER_VALIDATE_BOOLEAN);
		$show_stats   = filter_var($atts['show_stats'], FILTER_VALIDATE_BOOLEAN);

		$posts = $this->fetch_facebook_posts($count, $show_stats);

		if (is_wp_error($posts)) {
			if (current_user_can('manage_options')) {
				return '<div class="fbtp-error" role="alert">' . esc_html($posts->get_error_message()) . '</div>';
			}
			return '';
		}

		if (empty($posts)) {
			return '<div class="fbtp-empty">' . esc_html__('No posts to display.', 'fb-top-posts') . '</div>';
		}

		ob_start();
		?>
		<div class="fbtp-container fbtp-columns-<?php echo esc_attr((string) $columns); ?>">
			<?php foreach ($posts as $post) : ?>
				<?php
				if (! is_array($post)) {
					continue;
				}
				$permalink = isset($post['permalink_url']) ? $post['permalink_url'] : '';
				$text      = $this->get_post_text($post);
				$picture   = $this->get_post_image_url($post);
				$created   = isset($post['created_time']) ? $post['created_time'] : '';
				$reactions = isset($post['reactions']['summary']['total_count']) ? (int) $post['reactions']['summary']['total_count'] : 0;
				$comments  = isset($post['comments']['summary']['total_count']) ? (int) $post['comments']['summary']['total_count'] : 0;
				$img_alt           = $text !== '' ? wp_trim_words($text, 10, '…') : __('Facebook post', 'fb-top-posts');
				$show_placeholder  = $show_images && $picture === '' && $permalink !== '';
				$has_media_block   = $show_images && ( $picture !== '' || $show_placeholder );
				$meta_class        = 'fbtp-post-meta';
				if ($text === '' && ! $has_media_block) {
					$meta_class .= ' fbtp-post-meta--flush';
				}
				?>
				<article class="fbtp-post">
					<?php if ($show_images && $picture !== '') : ?>
						<div class="fbtp-post-image">
							<a href="<?php echo esc_url($permalink); ?>" target="_blank" rel="noopener noreferrer">
								<img src="<?php echo esc_url($picture); ?>" alt="<?php echo esc_attr($img_alt); ?>" loading="lazy" decoding="async" />
							</a>
						</div>
					<?php elseif ($show_placeholder) : ?>
						<div class="fbtp-post-image fbtp-post-image--placeholder">
							<a href="<?php echo esc_url($permalink); ?>" target="_blank" rel="noopener noreferrer" class="fbtp-post-placeholder-link">
								<span class="fbtp-post-placeholder-inner">
									<svg class="fbtp-post-placeholder-ico" viewBox="0 0 24 24" width="36" height="36" fill="currentColor" aria-hidden="true" focusable="false"><path d="M24 12.073c0-6.627-5.373-12-12-12s-12 5.373-12 12c0 5.99 4.388 10.954 10.125 11.854v-8.385H7.078v-3.47h3.047V9.43c0-3.007 1.792-4.669 4.533-4.669 1.312 0 2.686.235 2.686.235v2.953H15.83c-1.491 0-1.956.925-1.956 1.874v2.25h3.328l-.532 3.47h-2.796v8.385C19.612 23.027 24 18.062 24 12.073z"/></svg>
									<span class="fbtp-post-placeholder-text"><?php esc_html_e('Preview on Facebook', 'fb-top-posts'); ?></span>
								</span>
							</a>
						</div>
					<?php endif; ?>

					<div class="fbtp-post-content">
						<?php if ($text !== '') : ?>
							<p class="fbtp-post-message"><?php echo esc_html(wp_trim_words($text, 24, '…')); ?></p>
						<?php endif; ?>

						<div class="<?php echo esc_attr($meta_class); ?>">
							<?php if ($created !== '') : ?>
								<time class="fbtp-post-date" datetime="<?php echo esc_attr($created); ?>">
									<?php echo esc_html(date_i18n(get_option('date_format'), strtotime($created))); ?>
								</time>
							<?php endif; ?>

							<?php if ($show_stats) : ?>
							<div class="fbtp-post-stats" aria-label="<?php esc_attr_e('Engagement', 'fb-top-posts'); ?>">
								<span class="fbtp-stat fbtp-reactions">
									<span class="screen-reader-text"><?php esc_html_e('Reactions', 'fb-top-posts'); ?></span>
									<svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor" aria-hidden="true" focusable="false">
										<path d="M1 21h4V9H1v12zm22-11c0-1.1-.9-2-2-2h-6.31l.95-4.57.03-.32c0-.41-.17-.79-.44-1.06L14.17 1 7.59 7.59C7.22 7.95 7 8.45 7 9v10c0 1.1.9 2 2 2h9c.83 0 1.54-.5 1.84-1.22l3.02-7.05c.09-.23.14-.47.14-.73v-2z"/>
									</svg>
									<?php echo esc_html(number_format_i18n($reactions)); ?>
								</span>
								<span class="fbtp-stat fbtp-comments">
									<span class="screen-reader-text"><?php esc_html_e('Comments', 'fb-top-posts'); ?></span>
									<svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor" aria-hidden="true" focusable="false">
										<path d="M20 2H4c-1.1 0-2 .9-2 2v18l4-4h14c1.1 0 2-.9 2-2V4c0-1.1-.9-2-2-2zm0 14H6l-2 2V4h16v12z"/>
									</svg>
									<?php echo esc_html(number_format_i18n($comments)); ?>
								</span>
							</div>
							<?php endif; ?>
						</div>

						<?php if ($permalink !== '') : ?>
							<a href="<?php echo esc_url($permalink); ?>" class="fbtp-post-link" target="_blank" rel="noopener noreferrer">
								<?php esc_html_e('View on Facebook', 'fb-top-posts'); ?>
								<svg viewBox="0 0 24 24" width="14" height="14" fill="currentColor" aria-hidden="true" focusable="false">
									<path d="M19 19H5V5h7V3H5a2 2 0 00-2 2v14c0 1.1.9 2 2 2h14a2 2 0 002-2v-7h-2v7zM14 3v2h3.59l-9.83 9.83 1.41 1.41L19 6.41V10h2V3h-7z"/>
								</svg>
							</a>
						<?php endif; ?>
					</div>
				</article>
			<?php endforeach; ?>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Delete all plugin transients (cached Graph API responses).
	 */
	public function clear_cache() {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like('_transient_fbtp_posts_') . '%',
				$wpdb->esc_like('_transient_timeout_fbtp_posts_') . '%'
			)
		);
	}
}

add_action('plugins_loaded', array('FB_Top_Posts', 'get_instance'));

register_activation_hook(
	__FILE__,
	static function () {
		if (! get_option('fbtp_cache_duration')) {
			add_option('fbtp_cache_duration', 3600);
		}
	}
);

register_deactivation_hook(
	__FILE__,
	static function () {
		FB_Top_Posts::get_instance()->clear_cache();
	}
);
