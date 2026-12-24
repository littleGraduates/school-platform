<?php
declare(strict_types=1);

// Tools per role, and the switch that turns Tasks off for the whole school.
$_SERVER['HTTP_HOST'] = 'school.example';
require_once __DIR__ . '/../includes/api.php';

function same(mixed $got, mixed $want, string $what): void
{
    if ($got !== $want) throw new RuntimeException($what . ': ' . json_encode($got));
}

$GLOBALS['tasksOn'] = module_is_on('tasks');
if ($GLOBALS['tasksOn']) { echo "SKIP: Tasks is switched on in this database\n"; exit(0); }

$admin = ['id' => 1, 'role' => 'admin', 'modules' => []];
$aya   = ['id' => 2, 'role' => 'non_teaching', 'modules' => ['daycare', 'tasks']];
same(user_has_module($admin, 'tasks'), false, 'Admins do not see a switched-off tool');
same(user_has_module($aya, 'tasks'), false, 'A grant does not open a switched-off tool');
same(user_has_module($admin, 'fees'), true, 'Admins see everything else');
same(user_has_module($aya, 'daycare'), true, 'Other grants still work');
foreach ([$admin, $aya] as $who) {
    $keys = array_column(api_app_modules_for_access($who, 'https://school.example', false, false), 'key');
    same(in_array('tasks', $keys, true), false, 'The phone app is not offered Tasks');
}
same(isset(modules_available()['tasks']), false, 'Tasks cannot be handed out while it is off');

same(tool_roles(), ['teacher', 'non_teaching'], 'Admins have no tool list');
$change = role_tools_change(['fees', 'students', 'tasks'], ['students', 'plans']);
same($change['add'], ['plans'], 'Missing tools are added');
same($change['remove'], ['fees'], 'Extra tools are removed, a switched-off one is not mentioned');
same($change['result'], ['tasks', 'students', 'plans'], 'The switched-off grant is kept for later');
$none = role_tools_change(['students', 'tasks'], ['students']);
same([$none['add'], $none['remove']], [[], []], 'A switched-off grant alone is not a difference');

// Every grant the database accepts is in the list, or saving a person would drop it.
preg_match("/modules\s+SET\(([^)]+)\)/", (string)file_get_contents(__DIR__ . '/../sql/schema.sql'), $m);
$stored = array_map(static fn(string $v): string => trim($v, " '"), explode(',', $m[1]));
sort($stored);
$listed = array_keys(module_catalog());
sort($listed);
same($listed, $stored, 'The tool list matches users.modules');

echo "PASS: tools per role and the Tasks switch\n";
