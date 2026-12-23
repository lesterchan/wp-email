<?php
/**
 * Template variable expansion and the values fed into it.
 *
 * @package WP-EMail
 */

/**
 * Tests for the %VARIABLE% expander and the values it is fed.
 *
 * @covers WP_Email_Template
 */
class WP_Email_Template_Test extends WP_Email_TestCase {

	/**
	 * Post fixture.
	 *
	 * @var int
	 */
	private $post_id;

	/**
	 * Set up the fixtures for each test.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		$this->post_id = self::factory()->post->create(
			array(
				'post_title'   => 'Harness Post',
				'post_content' => 'One two three four five six seven eight nine ten.',
				'post_excerpt' => 'Harness excerpt.',
			)
		);
	}

	/**
	 * Put the fixture into the loop the way a theme would.
	 *
	 * @param int|null $id Post to load.
	 *
	 * @return void
	 */
	private function loop( $id = null ) {
		$this->go_to( get_permalink( $id ? $id : $this->post_id ) );
		the_post();
	}


	public function test_expand_replaces_tokens() {
		$this->assertSame(
			'Hi Bob, from Site',
			WP_Email_Template::expand(
				'Hi %NAME%, from %SITE%',
				array(
					'NAME' => 'Bob',
					'SITE' => 'Site',
				)
			),
			'Every token in the map is substituted.'
		);
	}

	public function test_expand_replaces_every_occurrence() {
		$this->assertSame(
			'Bob and Bob',
			WP_Email_Template::expand( '%NAME% and %NAME%', array( 'NAME' => 'Bob' ) ),
			'A token is replaced everywhere it appears, not only the first time.'
		);
	}

	public function test_expand_leaves_unknown_tokens_visible() {
		// A typo in a template should be obvious to whoever wrote it, not
		// silently swallowed.
		$this->assertSame(
			'%NOPE% Bob',
			WP_Email_Template::expand( '%NOPE% %NAME%', array( 'NAME' => 'Bob' ) ),
			'A token with no value is left visible rather than blanked.'
		);
	}

	public function test_expand_does_not_rescan_replacements() {
		$out = WP_Email_Template::expand(
			'%A%',
			array(
				'A' => '%B%',
				'B' => 'should not appear',
			)
		);

		$this->assertSame( '%B%', $out, 'A replacement is not rescanned, so a value that looks like a token stays a value.' );
	}

	public function test_expand_casts_non_strings() {
		$this->assertSame( '42', WP_Email_Template::expand( '%N%', array( 'N' => 42 ) ), 'A value that is not a string is cast rather than dropped.' );
	}

	public function test_expand_handles_an_empty_template() {
		$this->assertSame( '', WP_Email_Template::expand( '', array( 'A' => 'b' ) ), 'An empty template expands to nothing.' );
	}


	public function test_post_vars_describes_the_current_post() {
		$this->loop();

		$vars = WP_Email_Template::post_vars();

		$this->assertSame( 'Harness Post', $vars['EMAIL_POST_TITLE'], 'The post title is described.' );
		$this->assertSame( get_bloginfo( 'name' ), $vars['EMAIL_BLOG_NAME'], 'The site name.' );
		$this->assertSame( get_bloginfo( 'url' ), $vars['EMAIL_BLOG_URL'], 'The site URL.' );
		$this->assertSame( get_permalink( $this->post_id ), $vars['EMAIL_PERMALINK'], 'And the permalink.' );
		$this->assertNotEmpty( $vars['EMAIL_POST_DATE'], 'The post date token resolves to something rather than an empty string.' );
	}

	public function test_post_vars_supplies_everything_the_screen_advertises() {
		$this->loop();

		$supplied = array_keys( WP_Email_Template::post_vars() );

		// The sender/friend variables come from the submission, not from here.
		$from_submission = array(
			'EMAIL_YOUR_NAME',
			'EMAIL_YOUR_EMAIL',
			'EMAIL_YOUR_REMARKS',
			'EMAIL_FRIEND_NAME',
			'EMAIL_FRIEND_EMAIL',
			'EMAIL_POST_EXCERPT',
			'EMAIL_POST_CONTENT',
			'EMAIL_ERROR_MSG',
		);

		foreach ( WP_Email_Settings::template_meta() as $key => $meta ) {
			foreach ( $meta['vars'] as $var ) {
				$this->assertTrue(
					in_array( $var, $supplied, true ) || in_array( $var, $from_submission, true ),
					"Template '{$key}' advertises %{$var}% but nothing supplies it"
				);
			}
		}
	}


	public function test_title_uses_the_post_title() {
		$this->loop();

		$this->assertSame( 'Harness Post', WP_Email_Template::title(), 'The title is the post title.' );
	}

	public function test_title_honours_the_meta_override() {
		update_post_meta( $this->post_id, 'wp-email-title', 'Override Title' );

		$this->loop();

		$this->assertSame( 'Override Title', WP_Email_Template::title(), 'Unless the meta overrides it, which is what the override is for.' );
	}

	public function test_title_override_cannot_carry_script() {
		update_post_meta( $this->post_id, 'wp-email-title', '<img src=x onerror="alert(1)"><script>alert(2)</script><strong>Bold</strong> Title' );

		$this->loop();

		$title = WP_Email_Template::title();

		$this->assertStringNotContainsString( '<img', $title, 'Post meta skips KSES on save, so the override is filtered where it is read.' );
		$this->assertStringNotContainsString( '<script', $title, 'No script element survives.' );
		$this->assertStringContainsString( '<strong>Bold</strong> Title', $title, 'The inline markup core allows in a title is kept.' );
	}

	public function test_page_title_does_not_print_script_from_the_override() {
		update_post_meta( $this->post_id, 'wp-email-title', '<img src=x onerror="alert(1)">Override' );

		$this->loop();

		$title = WP_Email::filter_title( 'Harness Post' );

		$this->assertStringNotContainsString( 'onerror', $title, 'The /email/ page title is where the report showed the payload running.' );
		$this->assertStringContainsString( 'Override', $title, 'The override text itself still shows.' );
	}

	public function test_title_falls_back_when_the_override_is_only_markup() {
		update_post_meta( $this->post_id, 'wp-email-title', '<script></script>' );

		$this->loop();

		$this->assertSame( 'Harness Post', WP_Email_Template::title(), 'An override that filters to nothing falls back to the post title rather than printing a blank one.' );
	}

	public function test_title_marks_a_protected_post() {
		$protected = self::factory()->post->create(
			array(
				'post_title'    => 'Secret',
				'post_password' => 'hunter2',
			)
		);

		$this->loop( $protected );

		$this->assertStringContainsString( 'Protected:', WP_Email_Template::title(), 'A protected post is marked as protected.' );
		$this->assertStringContainsString( 'Secret', WP_Email_Template::title(), 'With its title after the marker.' );
	}

	public function test_title_marks_a_private_post() {
		$private = self::factory()->post->create(
			array(
				'post_title'  => 'Hidden',
				'post_status' => 'private',
			)
		);

		$GLOBALS['post'] = get_post( $private );

		$this->assertStringContainsString( 'Private:', WP_Email_Template::title(), 'And a private post is marked as private.' );
	}

	public function test_title_without_a_post_is_empty() {
		$GLOBALS['post'] = null;

		$this->assertSame( '', WP_Email_Template::title(), 'With no post in scope there is no title.' );
	}


	public function test_remark_reads_the_post_meta() {
		update_post_meta( $this->post_id, 'wp-email-remark', 'Worth a read' );

		$this->loop();

		$this->assertSame( 'Worth a read', WP_Email_Template::remark(), 'The remark is read from the post meta.' );
	}

	public function test_remark_is_empty_when_unset() {
		$this->loop();

		$this->assertSame( '', WP_Email_Template::remark(), 'And is empty when there is none, rather than a notice.' );
	}


	public function test_category_lists_the_terms() {
		$term = self::factory()->category->create( array( 'name' => 'Reviews' ) );
		wp_set_post_categories( $this->post_id, array( $term ) );

		$this->loop();

		$this->assertStringContainsString( 'Reviews', WP_Email_Template::category(), 'The category list names the term.' );
		$this->assertStringContainsString( '<a href=', WP_Email_Template::category(), 'And links to it.' );
	}

	public function test_category_accepts_a_separator() {
		$one = self::factory()->category->create( array( 'name' => 'Alpha' ) );
		$two = self::factory()->category->create( array( 'name' => 'Beta' ) );
		wp_set_post_categories( $this->post_id, array( $one, $two ) );

		$this->loop();

		$this->assertStringContainsString( ' | ', WP_Email_Template::category( ' | ' ), 'The separator is what goes between them.' );
	}


	public function test_content_returns_the_whole_body() {
		$this->loop();

		$this->assertStringContainsString( 'One two three', WP_Email_Template::content(), 'The content starts at the beginning.' );
		$this->assertStringContainsString( 'ten', WP_Email_Template::content(), 'And runs to the end, because no snippet is configured.' );
	}

	public function test_content_respects_the_snippet_setting() {
		$options                       = WP_Email_Options::all();
		$options['sending']['snippet'] = 3;
		WP_Email_Options::update( $options );

		$this->loop();

		$content = WP_Email_Template::content();

		$this->assertStringContainsString( 'One two three ...', $content, 'With a snippet configured the content is cut at the limit.' );
		$this->assertStringNotContainsString( 'ten', $content, 'So what is past it is not sent.' );
	}

	public function test_content_alt_strips_markup() {
		$this->assertStringNotContainsString( '<p>', WP_Email_Template::content_alt(), 'The alternate content carries no markup.' );
	}

	public function test_raw_content_refuses_a_protected_post() {
		$protected = self::factory()->post->create(
			array(
				'post_content'  => 'Secret body text',
				'post_password' => 'hunter2',
			)
		);

		$this->loop( $protected );

		$content = WP_Email_Template::raw_content();

		$this->assertStringNotContainsString( 'Secret body text', $content, 'A protected post does not give up its body.' );
		$this->assertStringContainsString( 'Password Protected Post', $content, 'It says it is protected instead.' );
	}

	public function test_raw_content_flattens_a_multipage_post() {
		$paged = self::factory()->post->create(
			array( 'post_content' => 'Page one body.<!--nextpage-->Page two body.' )
		);

		$this->loop( $paged );

		$content = WP_Email_Template::raw_content();

		// The e-mail carries the whole article, never a single <!--nextpage-->
		// slice.
		$this->assertStringContainsString( 'Page one body.', $content, 'The first page of a multipage post is included.' );
		$this->assertStringContainsString( 'Page two body.', $content, 'And the second, so the whole post is sent.' );
	}

	public function test_raw_content_neuters_its_own_shortcodes() {
		$with_link = self::factory()->post->create(
			array( 'post_content' => 'Before [email_link] after [donotemail]hidden[/donotemail]' )
		);

		$this->loop( $with_link );

		$content = WP_Email_Template::raw_content();

		// An e-mail must not carry the "email this" link that produced it, nor
		// content the author marked as not-for-email.
		$this->assertStringNotContainsString( 'hidden', $content, 'What the exclusion shortcode wraps is not sent.' );
		$this->assertStringContainsString( 'Before', $content, 'What comes before it is.' );
		$this->assertStringContainsString( 'after', $content, 'And what comes after.' );
	}

	public function test_raw_content_restores_the_shortcodes() {
		$this->loop();

		WP_Email_Template::raw_content();

		$this->assertSame( 'kept', do_shortcode( '[donotemail]kept[/donotemail]' ), 'The exclusion shortcode works again afterwards.' );
		$this->assertStringContainsString( '<a ', do_shortcode( '[email_link]' ), 'And so does the link shortcode.' );
	}

	public function test_raw_content_does_not_disturb_other_shortcodes() {
		add_shortcode( 'harness_other', static fn() => 'OTHER' );

		$this->loop();
		WP_Email_Template::raw_content();

		$this->assertSame( 'OTHER', do_shortcode( '[harness_other]' ), 'While a shortcode of somebody else is never disturbed at all.' );

		remove_shortcode( 'harness_other' );
	}


	public function test_words_trims_to_the_word_count() {
		$this->assertSame( 'one two three ...', WP_Email_Template::words( 'one two three four five', 3 ), 'A text past the word limit is cut and given an ellipsis.' );
	}

	public function test_words_counts_words_across_whitespace_without_flattening_lines() {
		$this->assertSame( "One\ntwo ...", WP_Email_Template::words( "One\ntwo\tthree four", 2 ), 'A line break and a tab each separate words, and the line break is kept.' );
		$this->assertSame( 'One   two ...', WP_Email_Template::words( 'One   two three', 2 ), 'Repeated spaces are one separator, and are kept.' );
	}

	public function test_words_never_cuts_inside_a_character() {
		// These hold the bytes 0xA0 and 0x85, which PCRE can take for whitespace.
		$this->assertSame( 'voilà ...', WP_Email_Template::words( 'voilà café noir', 1 ), 'An accented letter is not split.' );
		$this->assertSame( '充電 ...', WP_Email_Template::words( '充電 器 x', 1 ), 'Nor is a Chinese character.' );
	}

	/**
	 * The HTML body cut to a limit.
	 *
	 * @param string $html  What the_content returns.
	 * @param int    $limit Word limit.
	 *
	 * @return string
	 */
	private function html_snippet( $html, $limit ) {
		$options                       = WP_Email_Options::all();
		$options['sending']['snippet'] = $limit;
		WP_Email_Options::update( $options );

		$this->loop();

		$filter = static fn() => $html;

		add_filter( 'the_content', $filter, PHP_INT_MAX );

		$content = WP_Email_Template::content();

		remove_filter( 'the_content', $filter, PHP_INT_MAX );

		return $content;
	}

	/**
	 * HTML, a word limit, and the snippet expected of them.
	 *
	 * @return array<string, array{string, int, string}>
	 */
	public static function data_html_snippets() {
		$list = "<ul>\n<li>One</li>\n<li>Two</li>\n</ul>\n";

		return array(
			'a tag on its own line'     => array( $list, 1, "<ul>\n<li>One</li> ..." ),
			'content within the limit'  => array( $list, 2, $list . ' ...' ),
			'a tag with attributes'     => array( '<p class="a b">One <a href="#" title="c d">two</a> three</p>', 2, '<p class="a b">One <a href="#" title="c d">two</a> ...' ),
			'a comment'                 => array( "<!-- a > b -->\n<p>One two</p>", 1, "<!-- a > b -->\n<p>One ..." ),
			'a less-than sign in prose' => array( '<p>if 1 < 2 then stop</p>', 3, '<p>if 1 < ...' ),
			'multibyte text'            => array( '<p>voilà 充電 noir</p>', 2, '<p>voilà 充電 ...' ),
		);
	}

	/**
	 * Only visible words count towards the limit.
	 *
	 * @dataProvider data_html_snippets
	 *
	 * @param string $html     What the_content returns.
	 * @param int    $limit    Word limit.
	 * @param string $expected The snippet.
	 *
	 * @return void
	 */
	public function test_html_snippets_count_visible_words( $html, $limit, $expected ) {
		$this->assertSame( $expected, $this->html_snippet( $html, $limit ), 'Tags are kept whole and not counted as words.' );
	}

	public function test_words_handles_a_length_beyond_the_text() {
		$this->assertSame( 'one two ...', WP_Email_Template::words( 'one two', 10 ), 'And one within it is returned whole.' );
	}


	public function test_characters_trims_to_the_character_count() {
		$this->assertSame( 'abcde...', WP_Email_Template::characters( 'abcdefghij', 5 ), 'A text past the character limit is cut and given an ellipsis.' );
	}

	public function test_characters_leaves_short_text_alone() {
		$this->assertSame( 'abc', WP_Email_Template::characters( 'abc', 10 ), 'And one within it is returned whole.' );
	}

	public function test_characters_encodes_markup() {
		$out = WP_Email_Template::characters( 'Bad <script>alert(1)</script>', 100 );

		$this->assertStringNotContainsString( '<script>', $out, 'Markup in the text is not passed through.' );
		$this->assertStringContainsString( '&lt;script&gt;', $out, 'It is encoded instead.' );
	}
}
