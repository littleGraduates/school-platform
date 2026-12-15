<?php
declare(strict_types=1);
$topics=si_academic($settings);
if (!$topics) {si_require(!$post);echo '<p>No academic tools are enabled.</p>';return;}
$categories=['Teaching and planning'=>array_intersect_key($topics,array_flip(['week','montessori','phonics','maths','evs','activity'])),
    'Student support'=>array_intersect_key($topics,array_flip(['assessment','progress','practice']))];
$categories=array_filter(array_map('array_values',$categories));
echo '<p class="note">Use recorded observations for comments and reports. Include the learning goal, materials and class level for a new activity. Drafts leave student assessments unchanged.</p>';
require __DIR__.'/writer.php';
