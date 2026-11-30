<?php
/**
 * When blocks the editor saved are still the pattern the file referenced, and when they
 * are not.
 *
 * Taking a change for the pattern replaces someone's work with the reference, so every
 * edit here has to read as a difference. Taking the pattern for a change only costs a
 * reference, and says so; what the editor itself rewrites must still not count as one.
 *
 * @package PatternBuilder
 */

use TwentyBellows\PatternBuilder\Pattern_Builder_Save_To_Theme;

class Test_Save_To_Theme_Equality extends Pattern_Test_Case {
	/**
	 * The pairs that are the same block written two ways.
	 */
	const SAME = array(
		'entity &amp; vs & (artefact)',
		'entity &#8217; vs ’ (artefact)',
		'class order (artefact)',
		'style order (artefact)',
		'attr default explicit (artefact)',
		'align -> style.typography.textAlign (artefact per builder)',
		'indentation between block tags (artefact)',
		'a Spacer at the height it has by itself (artefact)',
		'a whole attribute at its default (artefact)',
		'an attribute with no value (artefact)',
	);

	/**
	 * A pattern and what the editor saved in its place, by what was done to it.
	 *
	 * @return array[] name => [ pattern, saved ].
	 */
	private function pairs() {
		$c = array();
		// name => [pattern, edited]
		$c['dyn: margin top->bottom'] = array( '<!-- wp:site-title {"style":{"spacing":{"margin":{"top":"20px"}}}} /-->', '<!-- wp:site-title {"style":{"spacing":{"margin":{"bottom":"20px"}}}} /-->' );
		$c['dyn: padding swap top/bottom'] = array( '<!-- wp:site-title {"style":{"spacing":{"padding":{"top":"10px","bottom":"20px"}}}} /-->', '<!-- wp:site-title {"style":{"spacing":{"padding":{"top":"20px","bottom":"10px"}}}} /-->' );
		$c['dyn: default-true bool set false (search showLabel)'] = array( '<!-- wp:search {"label":"Search","buttonText":"Go"} /-->', '<!-- wp:search {"label":"Search","showLabel":false,"buttonText":"Go"} /-->' );
		$c['dyn: nav showSubmenuIcon false'] = array( '<!-- wp:navigation /-->', '<!-- wp:navigation {"showSubmenuIcon":false} /-->' );
		$c['dyn: nav openSubmenusOnClick true vs hasIcon... (bool moved)'] = array( '<!-- wp:post-featured-image {"isLink":true} /-->', '<!-- wp:post-featured-image {"useFirstImageFromPost":true} /-->' );
		$c['dyn: featured image width/height swapped'] = array( '<!-- wp:post-featured-image {"width":"100px","height":"200px"} /-->', '<!-- wp:post-featured-image {"width":"200px","height":"100px"} /-->' );
		$c['dyn: query perPage/offset swapped'] = array( '<!-- wp:query {"queryId":1,"query":{"perPage":3,"offset":1,"postType":"post"}} --><div class="wp-block-query"></div><!-- /wp:query -->', '<!-- wp:query {"queryId":1,"query":{"perPage":1,"offset":3,"postType":"post"}} --><div class="wp-block-query"></div><!-- /wp:query -->' );
		$c['dyn: textColor->backgroundColor'] = array( '<!-- wp:site-title {"textColor":"contrast"} /-->', '<!-- wp:site-title {"backgroundColor":"contrast"} /-->' );
		$c['dyn: fontSize slug -> fontFamily slug same value'] = array( '<!-- wp:post-title {"fontSize":"large"} /-->', '<!-- wp:post-title {"fontFamily":"large"} /-->' );
		$c['dyn: template-part slug/tagName swapped'] = array( '<!-- wp:template-part {"slug":"header","tagName":"footer"} /-->', '<!-- wp:template-part {"slug":"footer","tagName":"header"} /-->' );
		$c['dyn: post-title level 2 -> isLink.. heading level change'] = array( '<!-- wp:post-title {"level":3} /-->', '<!-- wp:post-title {"level":4} /-->' );
		$c['static: group layout justifyContent -> verticalAlignment'] = array( '<!-- wp:group {"layout":{"type":"flex","justifyContent":"center"}} --><div class="wp-block-group"></div><!-- /wp:group -->', '<!-- wp:group {"layout":{"type":"flex","verticalAlignment":"center"}} --><div class="wp-block-group"></div><!-- /wp:group -->' );
		$c['static: group layout contentSize<->wideSize'] = array( '<!-- wp:group {"layout":{"type":"constrained","contentSize":"600px","wideSize":"900px"}} --><div class="wp-block-group"></div><!-- /wp:group -->', '<!-- wp:group {"layout":{"type":"constrained","contentSize":"900px","wideSize":"600px"}} --><div class="wp-block-group"></div><!-- /wp:group -->' );
		$c['static: lock move/remove swapped'] = array( '<!-- wp:paragraph {"lock":{"move":true,"remove":false}} --><p>A</p><!-- /wp:paragraph -->', '<!-- wp:paragraph {"lock":{"move":false,"remove":true}} --><p>A</p><!-- /wp:paragraph -->' );
		$c['static: lock added'] = array( '<!-- wp:paragraph --><p>A</p><!-- /wp:paragraph -->', '<!-- wp:paragraph {"lock":{"move":true,"remove":true}} --><p>A</p><!-- /wp:paragraph -->' );
		$c['static: templateLock false added'] = array( '<!-- wp:group --><div class="wp-block-group"></div><!-- /wp:group -->', '<!-- wp:group {"templateLock":false} --><div class="wp-block-group"></div><!-- /wp:group -->' );
		$c['bindings key content->url... (attr name differs)'] = array( '<!-- wp:paragraph {"metadata":{"bindings":{"content":{"source":"core/post-meta","args":{"key":"a"}}}}} --><p>A</p><!-- /wp:paragraph -->', '<!-- wp:paragraph {"metadata":{"bindings":{"style":{"source":"core/post-meta","args":{"key":"a"}}}}} --><p>A</p><!-- /wp:paragraph -->' );
		$c['bindings added'] = array( '<!-- wp:paragraph --><p>A</p><!-- /wp:paragraph -->', '<!-- wp:paragraph {"metadata":{"bindings":{"content":{"source":"core/post-meta","args":{"key":"a"}}}}} --><p>A</p><!-- /wp:paragraph -->' );
		$c['metadata.name label changed (builder: ignored)'] = array( '<!-- wp:paragraph {"metadata":{"name":"Intro"}} --><p>A</p><!-- /wp:paragraph -->', '<!-- wp:paragraph {"metadata":{"name":"Other"}} --><p>A</p><!-- /wp:paragraph -->' );
		$c['metadata.name with bindings changed'] = array( '<!-- wp:paragraph {"metadata":{"name":"Intro","bindings":{"content":{"source":"core/pattern-overrides"}}}} --><p>A</p><!-- /wp:paragraph -->', '<!-- wp:paragraph {"metadata":{"name":"Other","bindings":{"content":{"source":"core/pattern-overrides"}}}} --><p>A</p><!-- /wp:paragraph -->' );
		$c['anchor added'] = array( '<!-- wp:heading --><h2 class="wp-block-heading">A</h2><!-- /wp:heading -->', '<!-- wp:heading --><h2 class="wp-block-heading" id="x">A</h2><!-- /wp:heading -->' );
		$c['className added'] = array( '<!-- wp:paragraph --><p>A</p><!-- /wp:paragraph -->', '<!-- wp:paragraph {"className":"x"} --><p class="x">A</p><!-- /wp:paragraph -->' );
		$c['dyn className added'] = array( '<!-- wp:site-title /-->', '<!-- wp:site-title {"className":"x"} /-->' );
		$c['heading level'] = array( '<!-- wp:heading --><h2 class="wp-block-heading">A</h2><!-- /wp:heading -->', '<!-- wp:heading {"level":3} --><h3 class="wp-block-heading">A</h3><!-- /wp:heading -->' );
		$c['text one char'] = array( '<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->', '<!-- wp:paragraph --><p>Hellp</p><!-- /wp:paragraph -->' );
		$c['text case'] = array( '<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->', '<!-- wp:paragraph --><p>hello</p><!-- /wp:paragraph -->' );
		$c['text inner whitespace doubled (artefact-ish)'] = array( '<!-- wp:paragraph --><p>Hello world</p><!-- /wp:paragraph -->', '<!-- wp:paragraph --><p>Hello  world</p><!-- /wp:paragraph -->' );
		$c['text space before inline tag removed'] = array( '<!-- wp:paragraph --><p>Hello <strong>world</strong></p><!-- /wp:paragraph -->', '<!-- wp:paragraph --><p>Hello<strong>world</strong></p><!-- /wp:paragraph -->' );
		$c['text space between words inside link removed'] = array( '<!-- wp:paragraph --><p><a href="/a">A</a> <a href="/b">B</a></p><!-- /wp:paragraph -->', '<!-- wp:paragraph --><p><a href="/a">A</a><a href="/b">B</a></p><!-- /wp:paragraph -->' );
		$c['nbsp vs space'] = array( '<!-- wp:paragraph --><p>Hello world</p><!-- /wp:paragraph -->', '<!-- wp:paragraph --><p>Hello&nbsp;world</p><!-- /wp:paragraph -->' );
		$c['br added'] = array( '<!-- wp:paragraph --><p>Hello world</p><!-- /wp:paragraph -->', '<!-- wp:paragraph --><p>Hello<br>world</p><!-- /wp:paragraph -->' );
		$c['code block indentation'] = array( "<!-- wp:code --><pre class=\"wp-block-code\"><code>a\n  b</code></pre><!-- /wp:code -->", "<!-- wp:code --><pre class=\"wp-block-code\"><code>a\nb</code></pre><!-- /wp:code -->" );
		$c['preformatted newlines'] = array( "<!-- wp:preformatted --><pre class=\"wp-block-preformatted\">a\n\nb</pre><!-- /wp:preformatted -->", "<!-- wp:preformatted --><pre class=\"wp-block-preformatted\">a b</pre><!-- /wp:preformatted -->" );
		$c['entity &amp; vs & (artefact)'] = array( '<!-- wp:paragraph --><p>A &amp; B</p><!-- /wp:paragraph -->', '<!-- wp:paragraph --><p>A & B</p><!-- /wp:paragraph -->' );
		$c['entity &#8217; vs ’ (artefact)'] = array( '<!-- wp:paragraph --><p>It&#8217;s</p><!-- /wp:paragraph -->', '<!-- wp:paragraph --><p>It’s</p><!-- /wp:paragraph -->' );
		$c['entity &lt;b&gt; vs text'] = array( '<!-- wp:paragraph --><p>&lt;b&gt;</p><!-- /wp:paragraph -->', '<!-- wp:paragraph --><p><b></b></p><!-- /wp:paragraph -->' );
		$c['href change'] = array( '<!-- wp:paragraph --><p><a href="/a">A</a></p><!-- /wp:paragraph -->', '<!-- wp:paragraph --><p><a href="/b">A</a></p><!-- /wp:paragraph -->' );
		$c['href trailing slash'] = array( '<!-- wp:paragraph --><p><a href="/a">A</a></p><!-- /wp:paragraph -->', '<!-- wp:paragraph --><p><a href="/a/">A</a></p><!-- /wp:paragraph -->' );
		$c['rel/target added'] = array( '<!-- wp:paragraph --><p><a href="/a">A</a></p><!-- /wp:paragraph -->', '<!-- wp:paragraph --><p><a href="/a" target="_blank" rel="noreferrer noopener">A</a></p><!-- /wp:paragraph -->' );
		$c['rel order (noopener noreferrer)'] = array( '<!-- wp:paragraph --><p><a href="/a" rel="noreferrer noopener">A</a></p><!-- /wp:paragraph -->', '<!-- wp:paragraph --><p><a href="/a" rel="noopener noreferrer">A</a></p><!-- /wp:paragraph -->' );
		$c['img alt'] = array( '<!-- wp:image --><figure class="wp-block-image"><img src="/x.png" alt="a"/></figure><!-- /wp:image -->', '<!-- wp:image --><figure class="wp-block-image"><img src="/x.png" alt="b"/></figure><!-- /wp:image -->' );
		$c['img alt whitespace'] = array( '<!-- wp:image --><figure class="wp-block-image"><img src="/x.png" alt="a b"/></figure><!-- /wp:image -->', '<!-- wp:image --><figure class="wp-block-image"><img src="/x.png" alt="a  b"/></figure><!-- /wp:image -->' );
		$c['img src'] = array( '<!-- wp:image --><figure class="wp-block-image"><img src="/x.png" alt=""/></figure><!-- /wp:image -->', '<!-- wp:image --><figure class="wp-block-image"><img src="/y.png" alt=""/></figure><!-- /wp:image -->' );
		$c['class order (artefact)'] = array( '<!-- wp:paragraph --><p class="a b">A</p><!-- /wp:paragraph -->', '<!-- wp:paragraph --><p class="b a">A</p><!-- /wp:paragraph -->' );
		$c['style order (artefact)'] = array( '<!-- wp:paragraph --><p style="color:red;margin:0">A</p><!-- /wp:paragraph -->', '<!-- wp:paragraph --><p style="margin: 0; color: red;">A</p><!-- /wp:paragraph -->' );
		$c['style value with colon-space in url'] = array( '<!-- wp:paragraph --><p style="font-family:A : B">A</p><!-- /wp:paragraph -->', '<!-- wp:paragraph --><p style="font-family:A:B">A</p><!-- /wp:paragraph -->' );
		$c['duplicate class removed'] = array( '<!-- wp:paragraph --><p class="a a">A</p><!-- /wp:paragraph -->', '<!-- wp:paragraph --><p class="a">A</p><!-- /wp:paragraph -->' );
		$c['deep inner changed'] = array( '<!-- wp:group --><div class="wp-block-group"><!-- wp:group --><div class="wp-block-group"><!-- wp:paragraph --><p>A</p><!-- /wp:paragraph --></div><!-- /wp:group --></div><!-- /wp:group -->', '<!-- wp:group --><div class="wp-block-group"><!-- wp:group --><div class="wp-block-group"><!-- wp:paragraph --><p>B</p><!-- /wp:paragraph --></div><!-- /wp:group --></div><!-- /wp:group -->' );
		$c['inner freeform (classic) added inside group'] = array( '<!-- wp:group --><div class="wp-block-group"><!-- wp:paragraph --><p>A</p><!-- /wp:paragraph --></div><!-- /wp:group -->', "<!-- wp:group --><div class=\"wp-block-group\"><!-- wp:paragraph --><p>A</p><!-- /wp:paragraph -->\n\n<p>Classic text added</p>\n</div><!-- /wp:group -->" );
		$c['inner blocks reordered'] = array( '<!-- wp:group --><div class="wp-block-group"><!-- wp:paragraph --><p>A</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>B</p><!-- /wp:paragraph --></div><!-- /wp:group -->', '<!-- wp:group --><div class="wp-block-group"><!-- wp:paragraph --><p>B</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>A</p><!-- /wp:paragraph --></div><!-- /wp:group -->' );
		$c['attr default explicit (artefact)'] = array( '<!-- wp:paragraph {"dropCap":false} --><p>A</p><!-- /wp:paragraph -->', '<!-- wp:paragraph --><p>A</p><!-- /wp:paragraph -->' );
		$c['align -> style.typography.textAlign (artefact per builder)'] = array( '<!-- wp:paragraph {"align":"center"} --><p class="has-text-align-center">A</p><!-- /wp:paragraph -->', '<!-- wp:paragraph {"style":{"typography":{"textAlign":"center"}}} --><p class="has-text-align-center">A</p><!-- /wp:paragraph -->' );
		$c['dyn: textAlign center -> align center (block alignment!)'] = array( '<!-- wp:post-title {"textAlign":"center"} /-->', '<!-- wp:post-title {"align":"center"} /-->' );
		$c['dyn: align wide -> align full'] = array( '<!-- wp:post-title {"align":"wide"} /-->', '<!-- wp:post-title {"align":"full"} /-->' );
		$c['number "3" vs 3'] = array( '<!-- wp:post-title {"level":3} /-->', '<!-- wp:post-title {"level":"3"} /-->' );
		$c['nav link label'] = array( '<!-- wp:navigation-link {"label":"Home","url":"/"} /-->', '<!-- wp:navigation-link {"label":"/","url":"Home"} /-->' );
		$c['nav link opensInNewTab'] = array( '<!-- wp:navigation-link {"label":"Home","url":"/"} /-->', '<!-- wp:navigation-link {"label":"Home","url":"/","opensInNewTab":true} /-->' );
		$c['query inherit true->false'] = array( '<!-- wp:query {"query":{"inherit":true}} --><div class="wp-block-query"></div><!-- /wp:query -->', '<!-- wp:query {"query":{"inherit":false}} --><div class="wp-block-query"></div><!-- /wp:query -->' );
		$c['html comment in content'] = array( '<!-- wp:html --><div>a</div><!-- /wp:html -->', '<!-- wp:html --><div>a</div><script>alert(1)</script><!-- /wp:html -->' );
		$c['html block script body changed'] = array( '<!-- wp:html --><script>a()</script><!-- /wp:html -->', '<!-- wp:html --><script>b()</script><!-- /wp:html -->' );
		$c['html block style body changed'] = array( '<!-- wp:html --><style>a{color:red}</style><!-- /wp:html -->', '<!-- wp:html --><style>a{color:blue}</style><!-- /wp:html -->' );
		$c['html block comment changed'] = array( '<!-- wp:html --><div><!--[if IE]>x<![endif]--></div><!-- /wp:html -->', '<!-- wp:html --><div><!-- y --></div><!-- /wp:html -->' );
		$c['textarea / title text'] = array( '<!-- wp:html --><textarea>a</textarea><!-- /wp:html -->', '<!-- wp:html --><textarea>b</textarea><!-- /wp:html -->' );
		$c['svg changed'] = array( '<!-- wp:html --><svg><path d="M0 0"/></svg><!-- /wp:html -->', '<!-- wp:html --><svg><path d="M1 1"/></svg><!-- /wp:html -->' );
		$q = static function ( $query ) {
			return '<!-- wp:query {"queryId":1,"query":' . $query . '} --><div class="wp-block-query"></div><!-- /wp:query -->';
		};
		$p = static function ( $html, $attrs = '' ) {
			return '<!-- wp:paragraph' . ( '' === $attrs ? '' : ' ' . $attrs ) . ' -->' . $html . '<!-- /wp:paragraph -->';
		};
		// An object with nothing in it is not the same as none: a block reads the two apart.
		$c['empty style object vs none']                    = array( '<!-- wp:group {"style":{}} --><div class="wp-block-group"></div><!-- /wp:group -->', '<!-- wp:group --><div class="wp-block-group"></div><!-- /wp:group -->' );
		$c['empty layout object vs none']                   = array( '<!-- wp:buttons --><div class="wp-block-buttons"></div><!-- /wp:buttons -->', '<!-- wp:buttons {"layout":{}} --><div class="wp-block-buttons"></div><!-- /wp:buttons -->' );
		// A default is the whole attribute's, never a key's inside one.
		$c['query: keys of the default spelled']            = array( $q( '{"perPage":3,"sticky":"","exclude":[]}' ), $q( '{"perPage":3}' ) );
		$c['query: inherit turned on in a partial object']  = array( $q( '{"postType":"post","perPage":3}' ), $q( '{"postType":"post","perPage":3,"inherit":true}' ) );
		$c['query: order taken out of a partial object']    = array( $q( '{"postType":"post","perPage":3,"order":"asc"}' ), $q( '{"postType":"post","perPage":3}' ) );
		$c['query: the default order spelled in an object'] = array( $q( '{"postType":"post","order":"desc"}' ), $q( '{"postType":"post"}' ) );
		$c['style: one property twice, the other way round'] = array( $p( '<p style="color:red;color:blue">A</p>' ), $p( '<p style="color:blue;color:red">A</p>' ) );
		$c['a space before the words of a paragraph']       = array( $p( '<p>Hello</p>' ), $p( '<p> Hello</p>' ) );
		$c['a space after the words of a paragraph']        = array( $p( '<p>Hello</p>' ), $p( '<p>Hello </p>' ) );
		$c['a space before the words of a list item']       = array( '<!-- wp:list-item --><li>A</li><!-- /wp:list-item -->', '<!-- wp:list-item --><li> A</li><!-- /wp:list-item -->' );
		$c['spaces inside table cells']                     = array( '<!-- wp:table --><figure class="wp-block-table"><table><tbody><tr><td>A</td><td>B</td></tr></tbody></table></figure><!-- /wp:table -->', '<!-- wp:table --><figure class="wp-block-table"><table><tbody><tr><td>A </td><td> B</td></tr></tbody></table></figure><!-- /wp:table -->' );
		$c['spaces around a button\'s label']               = array( '<!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link wp-element-button">Go</a></div><!-- /wp:button -->', '<!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link wp-element-button"> Go </a></div><!-- /wp:button -->' );
		$c['a space after a summary\'s words']              = array( '<!-- wp:details --><details class="wp-block-details"><summary>Q</summary></details><!-- /wp:details -->', '<!-- wp:details --><details class="wp-block-details"><summary>Q </summary></details><!-- /wp:details -->' );
		$c['a newline for a space inside a sentence']       = array( $p( "<p>Hello\nworld</p>" ), $p( '<p>Hello world</p>' ) );
		$c['words added between two blocks']                = array( $p( '<p>A</p>' ), $p( '<p>A</p>' ) . "\n\nstray text\n\n" );
		$spacer = static function ( $attributes = ' {"height":"40px"}', $html = '' ) {
			return '<!-- wp:spacer' . $attributes . ' -->' . "\n" . '<div style="height:40px" aria-hidden="true" class="wp-block-spacer"' . $html . '></div>' . "\n" . '<!-- /wp:spacer -->';
		};
		// A Spacer's size is read from its attributes; everything else in its HTML is someone's.
		$c['an anchor given to a Spacer']                   = array( $spacer(), $spacer( ' {"height":"40px"}', ' id="jump-here"' ) );
		$c['a class given to a Spacer']                     = array( $spacer(), '<!-- wp:spacer {"height":"40px","className":"mine"} -->' . "\n" . '<div style="height:40px" aria-hidden="true" class="wp-block-spacer mine"></div>' . "\n" . '<!-- /wp:spacer -->' );
		$c['a Spacer made taller']                          = array( $spacer(), str_replace( '40px', '64px', $spacer() ) );
		$c['a Spacer at the height it has by itself (artefact)'] = array( str_replace( '40px', '100px', $spacer() ), str_replace( '40px', '100px', $spacer( '' ) ) );
		$c['indentation between block tags (artefact)']     = array( "<!-- wp:group -->\n<div class=\"wp-block-group\">\n\t<!-- wp:paragraph -->\n\t<p>A</p>\n\t<!-- /wp:paragraph -->\n</div>\n<!-- /wp:group -->", '<!-- wp:group --><div class="wp-block-group"><!-- wp:paragraph --><p>A</p><!-- /wp:paragraph --></div><!-- /wp:group -->' );
		$c['a whole attribute at its default (artefact)']   = array( '<!-- wp:post-title {"level":2} /-->', '<!-- wp:post-title /-->' );
		$c['an attribute with no value (artefact)']         = array( '<!-- wp:audio --><figure class="wp-block-audio"><audio controls src="https://example.com/a.mp3"></audio></figure><!-- /wp:audio -->', '<!-- wp:audio --><figure class="wp-block-audio"><audio controls="" src="https://example.com/a.mp3"></audio></figure><!-- /wp:audio -->' );
		return $c;
	}

	/**
	 * Every pair that is a change someone made.
	 *
	 * @return array[]
	 */
	public function changes() {
		return array_diff_key( $this->pairs(), array_flip( self::SAME ) );
	}

	/**
	 * Every pair that is one block written two ways.
	 *
	 * @return array[]
	 */
	public function rewritings() {
		return array_intersect_key( $this->pairs(), array_flip( self::SAME ) );
	}

	/**
	 * What the editor adds or rewrites without anyone asking, by what it does.
	 *
	 * @return array[] name => [ pattern, saved ], with %d for a menu's ID.
	 */
	public function editor_s_own() {
		return array(
			'nav gets ref from editor' => array( '<!-- wp:group --><div class="wp-block-group"><!-- wp:site-title /--><!-- wp:navigation /--></div><!-- /wp:group -->', '<!-- wp:group --><div class="wp-block-group"><!-- wp:site-title /--><!-- wp:navigation {"ref":%d} /--></div><!-- /wp:group -->' ),
			'query gets queryId' => array( '<!-- wp:query {"query":{"perPage":3}} --><div class="wp-block-query"></div><!-- /wp:query -->', '<!-- wp:query {"queryId":0,"query":{"perPage":3}} --><div class="wp-block-query"></div><!-- /wp:query -->' ),
			'query gets queryId 3' => array( '<!-- wp:query {"query":{"perPage":3}} --><div class="wp-block-query"></div><!-- /wp:query -->', '<!-- wp:query {"queryId":3,"query":{"perPage":3}} --><div class="wp-block-query"></div><!-- /wp:query -->' ),
			'self-closing img / vs none' => array( '<!-- wp:image --><figure class="wp-block-image"><img src="/x.png" alt=""></figure><!-- /wp:image -->', '<!-- wp:image --><figure class="wp-block-image"><img src="/x.png" alt=""/></figure><!-- /wp:image -->' ),
			'heading missing wp-block-heading class (old markup)' => array( '<!-- wp:heading --><h2>A</h2><!-- /wp:heading -->', '<!-- wp:heading --><h2 class="wp-block-heading">A</h2><!-- /wp:heading -->' ),
			'tagName div default' => array( '<!-- wp:group {"tagName":"div"} --><div class="wp-block-group"></div><!-- /wp:group -->', '<!-- wp:group --><div class="wp-block-group"></div><!-- /wp:group -->' ),
		);
	}

	/**
	 * What restoring makes of the saved blocks when the file referenced the pattern.
	 *
	 * @param string $pattern The pattern's markup.
	 * @param string $saved   What the editor saved in its place.
	 * @return string
	 */
	private function restored( $pattern, $saved ) {
		$this->register_pattern( 'pb-test/p', $pattern );

		return Pattern_Builder_Save_To_Theme::restore_references( $saved, array( $this->reference() ) );
	}

	/**
	 * The file's reference to the pattern.
	 *
	 * @return string
	 */
	private function reference() {
		return '<!-- wp:pattern {"slug":"pb-test/p"} /-->';
	}

	/**
	 * @dataProvider changes
	 */
	public function test_a_change_is_never_taken_for_the_pattern( $pattern, $saved ) {
		$this->assertNotSame( $this->reference(), $this->restored( $pattern, $saved ) );
	}

	/**
	 * A change read the other way round is a change too.
	 *
	 * @dataProvider changes
	 */
	public function test_a_change_is_a_change_in_either_direction( $pattern, $saved ) {
		$this->assertNotSame( $this->reference(), $this->restored( $saved, $pattern ) );
	}

	/**
	 * @dataProvider rewritings
	 */
	public function test_one_block_written_two_ways_is_the_pattern( $pattern, $saved ) {
		$this->assertSame( $this->reference(), $this->restored( $pattern, $saved ) );
		WP_Block_Patterns_Registry::get_instance()->unregister( 'pb-test/p' );
		$this->assertSame( $this->reference(), $this->restored( $saved, $pattern ) );
	}

	/**
	 * @dataProvider editor_s_own
	 */
	public function test_what_the_editor_adds_on_its_own_is_not_a_change( $pattern, $saved ) {
		$menu = self::factory()->post->create(
			array(
				'post_type'    => 'wp_navigation',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:page-list /-->',
			)
		);

		$this->assertSame( $this->reference(), $this->restored( $pattern, str_replace( '%d', (string) $menu, $saved ) ) );
	}

	/**
	 * A menu someone chose that is not the one the block would show by itself is a change.
	 */
	public function test_another_menu_than_the_site_s_own_is_a_change() {
		$chosen = self::factory()->post->create(
			array(
				'post_type'    => 'wp_navigation',
				'post_status'  => 'publish',
				'post_date'    => '2020-01-01 00:00:00',
				'post_content' => '<!-- wp:navigation-link {"label":"Old","url":"/old"} /-->',
			)
		);
		self::factory()->post->create(
			array(
				'post_type'    => 'wp_navigation',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:navigation-link {"label":"New","url":"/new"} /-->',
			)
		);

		$this->assertNotSame( $this->reference(), $this->restored( '<!-- wp:navigation /-->', '<!-- wp:navigation {"ref":' . $chosen . '} /-->' ) );
	}

	/**
	 * A menu written into its block and the same menu named by its ID are one block.
	 */
	public function test_a_menu_written_into_the_block_is_the_menu_named_by_its_id() {
		$menu = self::factory()->post->create(
			array(
				'post_type'    => 'wp_navigation',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:navigation-link {"label":"About","type":"page","id":7,"url":"' . home_url( '/about/' ) . '","kind":"post-type"} /-->',
			)
		);
		$written = "<!-- wp:navigation -->\n<!-- wp:navigation-link {\"label\":\"About\",\"type\":\"page\",\"url\":\"/about/\",\"kind\":\"post-type\"} /-->\n<!-- /wp:navigation -->";

		$this->assertSame( $this->reference(), $this->restored( $written, '<!-- wp:navigation {"ref":' . $menu . '} /-->' ) );
	}
}
