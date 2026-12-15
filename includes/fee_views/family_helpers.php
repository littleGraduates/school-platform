<?php
declare(strict_types=1);
function fi_form(array $state,int $anchor,string $action): void {
    fa_hidden(); ?>
<input type="hidden" name="process" value="family">
<input type="hidden" name="action" value="<?= e($action) ?>">
<input type="hidden" name="family" value="<?= $anchor ?>">
<input type="hidden" name="version" value="<?= e($state['token']) ?>">
<?php }

function fi_names(array $children,array $ids): string {
    return implode(' & ',array_map(static fn($id)=>fa_name($children[$id]),$ids));
}
