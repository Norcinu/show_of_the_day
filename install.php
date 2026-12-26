<?php
if (!defined('SMF'))
    die('No direct access...');

global $smcFunc;

$smcFunc['db_insert']('ignore',
    '{db_prefix}scheduled_tasks',
    array(
        'next_time' => 'int',
        'time_offset' => 'int',
        'time_regularity' => 'int',
        'time_unit' => 'string',
        'disabled' => 'int',
        'task' => 'string',
        'callable' => 'string',
    ),
    array(
        strtotime('today 08:00'),
        0,
        1,
        'd',
        0,
        'show_of_the_day',
        'Subs-ShowOfTheDay.php|scheduled_show_of_the_day',
    ),
    array('task')
);

add_integration_function('integrate_admin_areas', 'sotd_admin_areas', true, '$sourcedir/Subs-ShowOfTheDay.php');
add_integration_function('integrate_modify_modifications', 'sotd_modify_modifications', true, '$sourcedir/Subs-ShowOfTheDay.php');
