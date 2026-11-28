<?php
/**
 * Stands in for crouton's TableAdmin, which real crouton builds only when is_admin() is already true at plugin
 * load (crouton:crouton.php:27-35), so the test suite can't get its menu code from the real plugin.
 *
 * Like TableAdmin (admin/TableAdmin.php:50-131) it registers admin_menu at priority 10, creates the top-level
 * "Meeting Lists" menu there, fires BmltEnabled_Submenu with the slug, and adds its own submenu on that action.
 */
class CroutonAdminStub
{
    public const SLUG = 'bmlt-enabled-crouton';

    private bool $menuCreated = false;

    public static function register(): self
    {
        $stub = new self();
        add_action('BmltEnabled_Submenu', [$stub, 'submenu']);
        add_action('admin_menu', [$stub, 'menu']);

        return $stub;
    }

    public function menu(): void
    {
        if ($this->menuCreated) {
            return;
        }
        add_menu_page('Meeting Lists', 'Meeting Lists', 'manage_options', self::SLUG, '', 'dashicons-location-alt', null);
        do_action('BmltEnabled_Submenu', self::SLUG);
    }

    public function submenu(string $parent): void
    {
        $this->menuCreated = true;
        add_submenu_page($parent, 'Crouton Settings', 'Settings', 'manage_options', self::SLUG, '');
    }
}
