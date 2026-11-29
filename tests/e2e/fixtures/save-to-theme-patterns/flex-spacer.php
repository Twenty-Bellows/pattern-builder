<?php
/**
 * Title: Survive Flex Spacer
 * Slug: simple-theme/survive-flex-spacer
 * Inserter: no
 */
?>
<!-- wp:group {"layout":{"type":"flex","orientation":"vertical"}} -->
<div class="wp-block-group">
	<!-- wp:paragraph -->
	<p>Above the space.</p>
	<!-- /wp:paragraph -->

	<!-- wp:spacer {"height":"var:preset|spacing|40"} -->
	<div style="height:var(--wp--preset--spacing--40)" aria-hidden="true" class="wp-block-spacer"></div>
	<!-- /wp:spacer -->

	<!-- wp:paragraph -->
	<p>Below the space.</p>
	<!-- /wp:paragraph -->
</div>
<!-- /wp:group -->
