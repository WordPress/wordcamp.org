<?php
/**
 * Title: single-post
 * Slug: student-clubs/single-post
 * Inserter: no
 */

?>
<!-- wp:template-part {"slug":"header","area":"header"} /-->

<!-- wp:group {"metadata":{"name":"hero"},"style":{"spacing":{"padding":{"right":"var:preset|spacing|40","left":"var:preset|spacing|40","top":"5rem","bottom":"5rem"},"blockGap":"var:preset|spacing|70"}},"layout":{"type":"constrained","contentSize":"700px"}} -->
<div class="wp-block-group" style="padding-top:5rem;padding-right:var(--wp--preset--spacing--40);padding-bottom:5rem;padding-left:var(--wp--preset--spacing--40)"><!-- wp:group {"style":{"spacing":{"blockGap":"16px"},"dimensions":{"minHeight":"0px"},"layout":{"selfStretch":"fit","flexSize":""}},"layout":{"type":"constrained","contentSize":""}} -->
<div class="wp-block-group" style="min-height:0px"><!-- wp:post-title {"textAlign":"left","level":1} /-->

<!-- wp:post-date {"metadata":{"bindings":{"datetime":{"source":"core/post-data","args":{"field":"date"}}}},"className":"wp-block-post-date__modified-date","fontSize":"custom-2"} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group -->

<!-- wp:group {"metadata":{"name":"content"},"style":{"spacing":{"padding":{"right":"var:preset|spacing|40","left":"var:preset|spacing|40","top":"0rem","bottom":"5rem"},"blockGap":"var:preset|spacing|60"}},"layout":{"type":"constrained","contentSize":"700px"}} -->
<div class="wp-block-group" style="padding-top:0rem;padding-right:var(--wp--preset--spacing--40);padding-bottom:5rem;padding-left:var(--wp--preset--spacing--40)"><!-- wp:post-featured-image {"style":{"border":{"radius":{"topLeft":"8px","topRight":"8px","bottomLeft":"8px","bottomRight":"8px"}}}} /-->

<!-- wp:post-content {"style":{"spacing":{"blockGap":"var:preset|spacing|40"}}} /--></div>
<!-- /wp:group -->

<!-- wp:template-part {"slug":"footer","area":"footer"} /-->