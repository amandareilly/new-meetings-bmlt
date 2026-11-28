<?php

/*
Plugin Name: New Meetings BMLT
Plugin URI: https://wordpress.org/plugins/new-meetings-bmlt/
Contributors: talknerdy2mee
Author: talknerdy2mee
Description: New Meetings BMLT lists meetings that were first published in the last N days, using the public BMLT Semantic API, with the new_meetings shortcode.
Version: 1.0.0
Requires at least: 6.5
Requires PHP: 8.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
Text Domain: new-meetings-bmlt
Install: Drop this directory into the "wp-content/plugins/" directory and activate it.
*/

defined('ABSPATH') || exit;

const NEW_MEETINGS_VERSION = '1.0.0';

require __DIR__ . '/src/autoload.php';

// phpcs:disable PSR1.Classes.ClassDeclaration.MissingNamespace
class NewMeetingsBmlt
// phpcs:enable PSR1.Classes.ClassDeclaration.MissingNamespace
{
    /**
     * Singleton instance of the class.
     *
     * @var null|self
     */
    private static $instance = null;

    /**
     * The crouton page bridge, shared by crouton's two filters and the shortcode handler.
     *
     * @var \NewMeetings\CroutonBridge
     */
    private $bridge;

    /**
     * Hook the plugin setup to 'init', and crouton's filters now: they run on wp_enqueue_scripts, and
     * crouton is optional (the filters are inert without it).
     */
    public function __construct()
    {
        add_action('init', [$this, 'pluginSetup']);
        $this->bridge = new \NewMeetings\CroutonBridge();
        $this->bridge->register();
    }

    /**
     * Get the singleton instance.
     */
    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    /**
     * Register admin hooks in the admin and the shortcode on the frontend.
     *
     * M0 stub: later milestones add the settings page and the [new_meetings] handler.
     */
    public function pluginSetup(): void
    {
        if (is_admin()) {
            return;
        }

        add_shortcode('new_meetings', [$this, 'showMeetings']);
    }

    public function bridge(): \NewMeetings\CroutonBridge
    {
        return $this->bridge;
    }

    /**
     * Handler for the [new_meetings] shortcode.
     *
     * @param array|string $atts Shortcode attributes.
     */
    public function showMeetings($atts = []): string
    {
        return (new \NewMeetings\Shortcode($this->bridge))->render($atts);
    }
}

NewMeetingsBmlt::getInstance();

// The settings page. Hooked at load so its BmltEnabled_Submenu listener is in place before admin_menu runs.
(new NewMeetings\Settings())->register();
