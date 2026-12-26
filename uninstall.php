<?php
if (!defined('SMF'))
    die('No direct access...');

global $smcFunc, $modSettings;

remove_integration_function('integrate_admin_areas', 'sotd_admin_areas', true, '$sourcedir/Subs-ShowOfTheDay.php');
remove_integration_function('integrate_modify_modifications', 'sotd_modify_modifications', true, '$sourcedir/Subs-ShowOfTheDay.php');

$smcFunc['db_query']('', '
    DELETE FROM {db_prefix}scheduled_tasks
    WHERE task = {string:task}',
    array(
        'task' => 'show_of_the_day',
    )
);

$settings_to_remove = array(
    'sotd_board_id',
    'sotd_member_id',
    'sotd_topic_id',
    'sotd_artists',
    'sotd_last_id',
    'sotd_recent_ids',
);

$smcFunc['db_query']('', '
    DELETE FROM {db_prefix}settings
    WHERE variable IN ({array_string:settings})',
    array(
        'settings' => $settings_to_remove,
    )
);

foreach ($settings_to_remove as $key)
    unset($modSettings[$key]);

updateSettings(array('settings_updated' => time()));
