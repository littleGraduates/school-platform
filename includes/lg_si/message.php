<?php
declare(strict_types=1);
$categories=[
'Child update'=>['Appreciation','Health complaint','Stomach pain','Headache','Fever','Minor injury','Fall','Skin irritation','Eating habits','Refusing food','Toileting or diaper','Sleep','Emotions','Participation','Achievement','Missing belongings'],
'Daily'=>['Activity update','Tomorrow’s requirements','Snack reminder','Uniform','Books and bags','Homework','Schedule change','Holiday','Working day'],
'Academic'=>['Weekly syllabus','Phonics','CVC words','Maths','EVS','Practical life','Sensorial','Fine motor','Assessment','Progress report'],
'Events'=>['Birthday','Return gifts','Christmas','Onam','Sports Day','Field trip','Annual Day','Parent-child activity','Special day','Postponement'],
'Administrative'=>['Admission enquiry','Admission confirmation','Fee reminder','Documents','Uniform and books','Daycare','After-school registration'],
'Staff'=>['Instructions','Duties','Activity preparation','Event responsibilities','Handover','Staff announcement']];
if (!$post) {
    require_once __DIR__.'/examples.php';
    ?>
    <div class="si-row" data-examples>
    <strong>Try a note</strong>
    <?php foreach (SI_EXAMPLES as [$category,$label,$facts]): ?>
    <button type="button" data-example="<?= e($facts) ?>" data-topic="<?= e($category) ?>"><?= e($label) ?></button>
    <?php endforeach; ?>
    <a href="/lg_si/demo.php" target="_blank" rel="noopener">Teacher demo ↗</a>
    </div>
    <?php
}
require __DIR__.'/writer.php';
