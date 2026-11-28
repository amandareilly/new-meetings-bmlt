<?php

/**
 * Runs when the plugin is deleted from the Plugins screen: removes new_meetings_options,
 * new_meetings_state and every new_meetings_ transient, on each site of a network.
 */

defined('WP_UNINSTALL_PLUGIN') || exit;

require_once __DIR__ . '/src/autoload.php';

NewMeetings\Wp\Uninstaller::run();
