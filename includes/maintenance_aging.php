<?php
if (!isset($admin) || !$admin) exit;
$groups = md_aging($db,$user,$f);
?>
<section class="md-aging">
    <div class="md-match">
        <h2>Aging report</h2>
        <button class="md-btn" type="button" data-print>Print report</button>
    </div>
    <p><?= e(isset($f['branch'])?($branches[$f['branch']]??''):'All branches') ?> · <?= date('j M Y') ?> · <?= $counts['total'] ?> open · <?= $counts['late'] ?> overdue</p>
    <div class="md-bar"><?php foreach (MD_AGES as $key=>$label): $n = array_sum(array_column($groups,$key)); ?>
        <span class="md-<?= $key ?>" style="flex:<?= $n ?>"></span>
    <?php endforeach; ?></div>
    <div class="md-buckets">
        <?php foreach (MD_AGES as $key=>$label): ?>
        <a class="md-<?= $key ?>" href="<?= e(md_link(['age'=>$key,'sort'=>'oldest']+$base)) ?>"><i></i><?= $label ?><b><?= array_sum(array_column($groups,$key)) ?></b></a>
        <?php endforeach; ?>
    </div>
    <div class="md-scroll"><table>
        <thead><tr><th>Assigned to</th><th>Open</th><?php foreach (MD_AGES as $label): ?><th><?= $label ?></th><?php endforeach; ?><th>Overdue</th><th>Oldest</th></tr></thead>
        <tbody><?php foreach ($groups as $line): $person = $line['owner_id']?['owner'=>$line['owner_id']]:['view'=>'unassigned']; ?>
            <tr><th><a href="<?= e(md_link($person+$base)) ?>"><?= e($line['owner']) ?></a></th>
            <td><a href="<?= e(md_link($person+$base)) ?>"><?= $line['total'] ?></a></td>
            <?php foreach (MD_AGES as $key=>$label): ?><td><?= $line[$key]?'<a href="'.e(md_link(['age'=>$key]+$person+$base)).'">'.$line[$key].'</a>':'–' ?></td><?php endforeach; ?>
            <td><?php if ($line['late']): ?><a href="<?= e(md_link(['view'=>'late']+($line['owner_id']?$person:['owner'=>'none'])+$base)) ?>"><span class="md-red"><?= $line['late'] ?></span></a><?php else: ?>–<?php endif; ?></td>
            <td><?= $line['oldest'] ?>d</td></tr>
        <?php endforeach; ?></tbody>
    </table></div>
    <p>Age counts calendar days since the first report, including time spent waiting or reopened. An issue is overdue after its due date. Select a count to see the issues.</p>
</section>
