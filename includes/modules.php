<?php
declare(strict_types=1);

/**
 * The tools a person can be given (users.modules), which ones are switched off
 * for the whole school, and the usual tools of each role.
 *
 * What a person can open is still their own users.modules. The role lists are
 * the starting point for new people and are copied to existing people only when
 * an admin says so on /role_tools.php.
 */
require_once __DIR__ . '/functions.php';

/** Every tool, in the order admins see them: key => [name, what it is for]. */
function module_catalog(): array
{
    return [
        'montessori'  => ['Assessment', 'Observations and child progress'],
        'students'    => ['Students', 'Child records and daily class attendance'],
        'plans'       => ['Weekly Plans', 'Lesson plans, materials and notes to the Principal'],
        'materials'   => ['Materials', 'Daily material checks and replacement list'],
        'logbook'     => ['Logbook', 'Visitor, incident and pickup logs'],
        'daycare'     => ['Daycare', 'Daycare check-in and check-out'],
        'transport'   => ['Transport', 'Cab trips and pickup order'],
        'inventory'   => ['Inventory', 'Stock and supplies'],
        'crm'         => ['Admissions', 'Enquiries and follow-ups'],
        'wacrm'       => ['WhatsApp CRM', 'WhatsApp conversations with parents'],
        'postiz'      => ['Social media', 'Write and schedule posts'],
        'recruitment' => ['Recruitment', 'Job applicants and interviews'],
        'staff'       => ['Staff', 'Staff records, attendance, leave and payroll'],
        'fees'        => ['Fees', 'Family accounts, invoices and payments'],
        'expenses'    => ['Expenses', 'Expense claims and approvals'],
        'n8n'         => ['Automations', 'n8n workflows'],
        'tasks'       => ['Tasks', 'Team task board'],
    ];
}

/**
 * Is this tool in use at the school? Only Tasks can be switched off; it is off
 * unless an admin has switched it on at /role_tools.php. Its records are kept.
 */
function module_is_on(string $module): bool
{
    if ($module !== 'tasks') return true;
    // Command-line tests run without a database.
    if (!is_file(__DIR__ . '/config.php')) return false;
    return app_setting('tasks_enabled', '0') === '1';
}

/** The tools an admin can hand out today. */
function modules_available(): array
{
    return array_filter(module_catalog(), 'module_is_on', ARRAY_FILTER_USE_KEY);
}

/** Roles whose tools are chosen one by one. Admins always see everything. */
function tool_roles(): array
{
    return array_values(array_diff(assignable_roles(), ['admin']));
}

/** The usual tools saved for a role, or null when nobody has chosen them yet. */
function role_tools(string $role): ?array
{
    $saved = app_setting('role_tools_' . $role);
    if ($saved === null) return null;
    return array_values(array_intersect(array_keys(module_catalog()), explode(',', $saved)));
}

/**
 * What changes for a person if they get exactly their role's usual tools.
 * Tools that are switched off are left alone, so switching one back on
 * returns it to the people who had it.
 */
function role_tools_change(array $current, array $wanted): array
{
    $on = array_keys(modules_available());
    $wanted = array_intersect($wanted, $on);
    return [
        'add'    => array_values(array_diff($wanted, $current)),
        'remove' => array_values(array_diff(array_intersect($current, $on), $wanted)),
        'result' => array_values(array_unique(array_merge(array_diff($current, $on), $wanted))),
    ];
}

/** "Assessment, Students" */
function module_names(array $modules): string
{
    $catalog = module_catalog();
    return implode(', ', array_map(static fn(string $m): string => $catalog[$m][0] ?? $m, $modules));
}
