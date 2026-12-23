<?php
/**
 * WP-EMail class-wp-email-template.php
 *
 * @package WP-EMail
 */

defined( 'ABSPATH' ) || exit;

/**
 * Expands the %VARIABLE% templates and builds the values they are fed.
 *
 * @since 3.0.0
 */
class WP_Email_Template {

	/**
	 * Replace %VARIABLE% tokens in a template.
	 *
	 * Unknown tokens are left alone rather than blanked, so a typo in a
	 * template is visible to whoever wrote it instead of silently vanishing.
	 *
	 * @param string $template Template text.
	 * @param array  $vars     Token name (without the % signs) => replacement.
	 *
	 * @return string
	 */
	public static function expand( $template, array $vars ) {
		$pairs = array();

		foreach ( $vars as $name => $value ) {
			$pairs[ '%' . $name . '%' ] = (string) $value;
		}

		// strtr() rather than str_replace(): str_replace() walks the array and
		// re-scans its own output, so a value that happens to contain another
		// token would itself be expanded. strtr() makes a single pass.
		return strtr( (string) $template, $pairs );
	}

	/**
	 * The values shared by every template: the current post and the site.
	 *
	 * @return array
	 */
	public static function post_vars() {
		$category = self::category();

		return array(
			'EMAIL_POST_TITLE'    => self::title(),
			'EMAIL_POST_AUTHOR'   => get_the_author(),
			'EMAIL_POST_DATE'     => get_the_time( get_option( 'date_format' ) . ' (' . get_option( 'time_format' ) . ')', '', '', false ),
			'EMAIL_POST_CATEGORY' => $category,
			'EMAIL_BLOG_NAME'     => get_bloginfo( 'name' ),
			'EMAIL_BLOG_URL'      => get_bloginfo( 'url' ),
			'EMAIL_PERMALINK'     => get_permalink(),
		);
	}

	/**
	 * The post's categories as a linked list.
	 *
	 * @param string $separator Separator between categories.
	 * @param string $parents   How to display parents. See get_the_category_list().
	 *
	 * @return string
	 */
	public static function category( $separator = null, $parents = '' ) {
		if ( null === $separator ) {
			$separator = __( ',', 'wp-email' ) . ' ';
		}

		return get_the_category_list( $separator, $parents );
	}

	/**
	 * The title to use for the current post.
	 *
	 * Honours the wp-email-title post meta override, and mirrors core's
	 * "Protected:" / "Private:" prefixes.
	 *
	 * @return string
	 */
	public static function title() {
		$post = get_post();

		if ( ! $post ) {
			return '';
		}

		// Core runs post_title through KSES on save but never post meta, so any
		// author could store script here; give it the same tag set core allows
		// in a title. Filtered on read so values already stored are covered.
		$post_title = wp_kses_data( (string) get_post_meta( $post->ID, 'wp-email-title', true ) );

		if ( '' === trim( $post_title ) ) {
			$post_title = $post->post_title;
		}

		if ( ! empty( $post->post_password ) ) {
			/* translators: %s: Post title. */
			$post_title = sprintf( __( 'Protected: %s', 'wp-email' ), $post_title );
		} elseif ( 'private' === $post->post_status ) {
			/* translators: %s: Post title. */
			$post_title = sprintf( __( 'Private: %s', 'wp-email' ), $post_title );
		}

		return $post_title;
	}

	/**
	 * The pre-filled remark for the current post, if the author set one.
	 *
	 * @return string
	 */
	public static function remark() {
		$post = get_post();

		return $post ? (string) get_post_meta( $post->ID, 'wp-email-remark', true ) : '';
	}

	/**
	 * The post content as it should appear in an HTML e-mail.
	 *
	 * @return string
	 */
	public static function content() {
		$content = self::raw_content();
		$snippet = (int) WP_Email_Options::get( 'sending', 'snippet' );

		return $snippet > 0 ? self::html_words( $content, $snippet ) : $content;
	}

	/**
	 * The post content as it should appear in a plain text e-mail.
	 *
	 * @return string
	 */
	public static function content_alt() {
		remove_filter( 'the_content', 'wptexturize' );

		$content = wp_strip_all_tags( self::raw_content() );
		$snippet = (int) WP_Email_Options::get( 'sending', 'snippet' );

		return $snippet > 0 ? self::words( $content, $snippet ) : $content;
	}

	/**
	 * The current post's content, with the plugin's own shortcodes neutered.
	 *
	 * @return string
	 */
	public static function raw_content() {
		global $pages, $multipage, $numpages;

		if ( post_password_required() ) {
			return __( 'Password Protected Post', 'wp-email' );
		}

		$content = '';

		if ( $multipage && is_array( $pages ) ) {
			for ( $page = 0; $page < $numpages; $page++ ) {
				$content .= isset( $pages[ $page ] ) ? $pages[ $page ] : '';
			}
		} elseif ( is_array( $pages ) && isset( $pages[0] ) ) {
			$content = $pages[0];
		}

		$content = html_entity_decode( $content );
		$content = htmlspecialchars_decode( $content );

		// The e-mail body must not carry the "email this" link that produced
		// it, nor any content the author marked as not-for-email. Both are
		// restored afterwards so the rest of the request is unaffected -- the
		// pre-3.0.0 code swapped them out and left them swapped.
		$restore = array();

		foreach ( array( 'email_link', 'donotemail', 'donotprint' ) as $tag ) {
			if ( shortcode_exists( $tag ) ) {
				$restore[ $tag ] = $GLOBALS['shortcode_tags'][ $tag ];
				remove_shortcode( $tag );
				add_shortcode( $tag, '__return_empty_string' );
			}
		}

		$content = apply_filters( 'the_content', $content );

		foreach ( $restore as $tag => $callback ) {
			remove_shortcode( $tag );
			add_shortcode( $tag, $callback );
		}

		return $content;
	}

	/**
	 * Trim text to a number of words.
	 *
	 * @param string $text   Text to trim.
	 * @param int    $length Word count.
	 *
	 * @return string
	 */
	public static function words( $text, $length = 0 ) {
		$text   = (string) $text;
		$length = (int) $length;

		// Keep the original spacing inside the snippet, including paragraph breaks.
		$limit = $length > 0 && $length < PHP_INT_MAX ? $length + 1 : -1;
		// Not \s or \v: both can match a byte inside a UTF-8 character.
		$words = preg_split( '/[ \t\r\n\f\x0B]+/', $text, $limit, PREG_SPLIT_NO_EMPTY | PREG_SPLIT_OFFSET_CAPTURE );
		if ( false === $words ) {
			return ' ...';
		}

		$last = $length < 0 ? count( $words ) + $length : min( $length, count( $words ) );

		if ( $last <= 0 ) {
			return ' ...';
		}

		list( $word, $offset ) = $words[ $last - 1 ];

		return substr( $text, 0, $offset + strlen( $word ) ) . ' ...';
	}

	/**
	 * Trim HTML to a number of visible words, never cutting inside a tag.
	 *
	 * @param string $html   HTML to trim.
	 * @param int    $length Word count, at least 1.
	 *
	 * @return string
	 */
	private static function html_words( $html, $length ) {
		$html  = (string) $html;
		$tag   = '<!--.*?(?:-->|\z)|<\/?[a-z][^>]*>';
		$space = ' \t\r\n\f\x0B';

		// Tags standing alone are skipped; tags touching a word belong to it.
		$pattern = "/(?:{$tag})++(?=[{$space}]|\\z)(*SKIP)(*FAIL)"
			. "|(?:{$tag})*+[^{$space}](?:{$tag}|[^{$space}<]++|<)*+/is";

		$count = preg_match_all( $pattern, $html, $matches, PREG_OFFSET_CAPTURE );

		if ( ! $count || $count <= $length ) {
			return $html . ' ...';
		}

		list( $word, $offset ) = $matches[0][ $length - 1 ];

		return substr( $html, 0, $offset + strlen( $word ) ) . ' ...';
	}

	/**
	 * Trim text to a number of characters, entity-encoding the result.
	 *
	 * ENT_QUOTES rather than ENT_COMPAT, so a single quote is encoded too. The
	 * sibling branch that does not truncate uses esc_html(), which encodes both
	 * -- so the two escaped to different standards, and the truncating one is
	 * the branch the widget takes by default. Nothing shipped puts this in a
	 * single-quoted attribute, but "safe because of how the stock template
	 * happens to quote things" is not a property worth keeping.
	 *
	 * @param string $text   Text to trim.
	 * @param int    $length Character count.
	 *
	 * @return string
	 */
	public static function characters( $text, $length = 0 ) {
		$charset = get_option( 'blog_charset' );
		$text    = html_entity_decode( (string) $text, ENT_QUOTES, $charset );

		if ( mb_strlen( $text ) > $length ) {
			return htmlentities( mb_substr( $text, 0, (int) $length ), ENT_QUOTES, $charset ) . '...';
		}

		return htmlentities( $text, ENT_QUOTES, $charset );
	}
}
