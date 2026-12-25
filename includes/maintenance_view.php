<?php
declare(strict_types=1);

function md_icon(string $name): string
{
    $paths = [
        'repair'=>'M14 6a5 5 0 0 0-6 6L2 18a2.8 2.8 0 0 0 4 4l6-6a6 6 0 0 0 8-7l-4 4-4-4 4-4z',
        'water'=>'M12 2C10 6 5 10 5 15a7 7 0 0 0 14 0c0-5-5-9-7-13ZM8 15q0 3 3 3',
        'power'=>'M14 2 4 14h7l-1 8 10-12h-7z',
        'safety'=>'M12 2 3 6v5c0 5 4 9 9 11 5-2 9-6 9-11V6zM12 8v5m0 3h.01',
        'play'=>'M2 21 8 4h8l6 17M8 4v10m8-10v10m-9 0h10v3H7z',
        'space'=>'M9 3H3v6m12-6h6v6M3 15v6h6m12-6v6h-6M3 3l6 6m6 6 6 6M3 21l6-6m6-6 6-6',
        'clean'=>'m10 3 2.4 6.6L19 12l-6.6 2.4L10 21l-2.4-6.6L1 12l6.6-2.4zM19 2v5m-2.5-2.5h5M20 17v4m-2-2h4',
        'supplies'=>'M3 7 12 2l9 5v10l-9 5-9-5zM3 7l9 5 9-5m-9 5v10M7 5l9 5',
        'tech'=>'M3 4h18v13H3zM8 21h8m-4-4v4',
        'other'=>'M3 4h18v14H9l-5 4v-4H3zM8 9h8m-8 4h4',
        'mic'=>'M9 5a3 3 0 0 1 6 0v7a3 3 0 0 1-6 0zM5 11a7 7 0 0 0 14 0M12 18v4m-4 0h8',
        'photo'=>'M3 6h4l2-3h6l2 3h4v14H3zM16 13a4 4 0 1 0-8 0 4 4 0 1 0 8 0',
        'urgent'=>'M12 3 2 20h20zM12 9v5m0 3h.01',
        'late'=>'M22 12a10 10 0 1 1-20 0 10 10 0 1 1 20 0M12 6v6l4 2',
        'review'=>'M9 4H5v17h14V4h-4m-6-2h6v4H9zm0 11 2 2 4-5',
        'unassigned'=>'M4 21a7 7 0 0 1 14 0M15 7a4 4 0 1 1-8 0 4 4 0 1 1 8 0M19 9h4',
        'mine'=>'M4 21a7 7 0 0 1 14 0M15 7a4 4 0 1 1-8 0 4 4 0 1 1 8 0',
        'open'=>'M3 6h7l2 2h9v12H3zM3 13h5l2 3h4l2-3h5',
        'plus'=>'M12 4v16M4 12h16', 'close'=>'M5 5l14 14M19 5 5 19','arrow'=>'m9 6 6 6-6 6',
        'chart'=>'M4 20V9m8 11V3m8 17v-7', 'pin'=>'M20 10q0 5-8 12Q4 15 4 10a8 8 0 0 1 16 0M15 10a3 3 0 1 1-6 0 3 3 0 0 1 6 0',
        'search'=>'M17 10a7 7 0 1 1-14 0 7 7 0 1 1 14 0m-2 5 6 6',
        'filter'=>'M3 7h4m4 0h10M3 17h10m4 0h4M11 7a2 2 0 1 1-4 0 2 2 0 0 1 4 0M17 17a2 2 0 1 1-4 0 2 2 0 0 1 4 0',
        'download'=>'M12 3v12m-5-5 5 5 5-5M4 16v5h16v-5',
        'back'=>'M20 12H4m7-7-7 7 7 7','stop'=>'M6 6h12v12H6z'
    ];
    return '<svg class="md-icon" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linejoin="round" stroke-linecap="round"><path d="'.$paths[$name].'"/></svg>';
}

function md_link(array $query = []): string
{
    $query = array_filter($query,static fn($v)=>$v!==null && $v!=='');
    return '/maintenance/index.php'.($query ? '?'.http_build_query($query) : '');
}

function md_options(array $items, $selected): void
{
    foreach ($items as $key=>$label) {
        echo '<option value="'.e((string)$key).'"'.((string)$key===(string)$selected?' selected':'').'>'.e($label).'</option>';
    }
}

function md_badge(array $r): string
{
    return '<span class="md-badge md-'.e($r['status']).'">'.MD_STATES[$r['status']].'</span>';
}

function md_age(array $r): string
{
    $days = (int)$r['age_days'];
    if ($days === 0) return $r['status']==='closed' ? 'Same day' : 'Today';
    return $days.($days===1?' day':' days');
}

function md_due(array $r): string
{
    if ($r['status']==='closed') return 'Closed '.date('j M',strtotime($r['closed_at']));
    if ($r['overdue']) return 'Overdue · '.date('j M',strtotime($r['due_on']));
    return $r['due_on']===date('Y-m-d') ? 'Due today' : 'Due '.date('j M',strtotime($r['due_on']));
}

function md_token(): void
{
    echo '<input type="hidden" name="_csrf" value="'.e(csrf_token()).'">';
}
