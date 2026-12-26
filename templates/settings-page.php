<?php

/**
 * The New Meetings settings page. Included by NewMeetings\Settings::render(), which sets $view.
 *
 * @var array<string, mixed> $view
 */

defined('ABSPATH') || exit;

$name = $view['name'];
$o = $view['o'];
$status = $view['status'];
?>
<div class="wrap">
    <h1><?php esc_html_e('New Meetings', 'new-meetings-bmlt'); ?></h1>
    <?php settings_errors(); ?>
    <?php if (is_array($view['refresh'])) : ?>
        <div class="notice <?php echo esc_attr($view['refresh'][0]); ?>"><p><?php echo esc_html($view['refresh'][1]); ?></p></div>
    <?php endif; ?>

    <form method="post" action="options.php">
        <?php settings_fields('new_meetings'); ?>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><label for="new_meetings_root_server"><?php esc_html_e('Root server', 'new-meetings-bmlt'); ?></label></th>
                <td>
                    <input type="url" class="regular-text code" id="new_meetings_root_server" name="<?php echo esc_attr($name); ?>[root_server]" value="<?php echo esc_attr($o['root_server']); ?>" placeholder="https://example.org/main_server">
                    <p class="description"><?php esc_html_e('Save the root server first: the service body list below is loaded from the saved one.', 'new-meetings-bmlt'); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="new_meetings_services"><?php esc_html_e('Service body', 'new-meetings-bmlt'); ?></label></th>
                <td>
                    <?php if ($view['bodies_loaded']) : ?>
                        <select multiple id="new_meetings_services" class="new-meetings-body-picker" name="<?php echo esc_attr($name); ?>[services][]" data-placeholder="<?php esc_attr_e('Choose service bodies', 'new-meetings-bmlt'); ?>" style="min-width:25em">
                            <?php foreach ($view['bodies'] as $id => $label) : ?>
                                <option value="<?php echo esc_attr((string) $id); ?>"<?php selected(in_array($id, $view['selected'], true)); ?>><?php echo esc_html($label); ?></option>
                            <?php endforeach; ?>
                            <?php foreach ($view['selected'] as $id) : ?>
                                <?php if (!isset($view['bodies'][$id])) : ?>
                                    <option value="<?php echo esc_attr((string) $id); ?>" selected><?php echo esc_html(sprintf(/* translators: %d: service body ID */ __('Unknown body (%d)', 'new-meetings-bmlt'), $id)); ?></option>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </select>
                        <p class="description"><?php esc_html_e('The meetings of these service bodies are checked for new ones.', 'new-meetings-bmlt'); ?></p>
                    <?php else : ?>
                        <input type="text" class="regular-text code" id="new_meetings_services" name="<?php echo esc_attr($name); ?>[services]" value="<?php echo esc_attr(implode(', ', $view['selected'])); ?>" placeholder="12, 34">
                        <p class="description"><?php esc_html_e('Service body IDs, separated by commas.', 'new-meetings-bmlt'); ?></p>
                        <?php if ($view['bodies_error'] !== '') : ?>
                            <p class="description"><strong><?php esc_html_e('The service body list could not be loaded:', 'new-meetings-bmlt'); ?></strong> <?php echo esc_html($view['bodies_error']); ?></p>
                        <?php elseif ($o['root_server'] === '') : ?>
                            <p class="description"><?php esc_html_e('Save a root server to get a searchable list of service bodies.', 'new-meetings-bmlt'); ?></p>
                        <?php endif; ?>
                    <?php endif; ?>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('Include child bodies', 'new-meetings-bmlt'); ?></th>
                <td>
                    <input type="hidden" name="<?php echo esc_attr($name); ?>[recursive]" value="0">
                    <label><input type="checkbox" name="<?php echo esc_attr($name); ?>[recursive]" value="1"<?php checked((int) $o['recursive'], 1); ?>> <?php esc_html_e('Also list meetings of the areas under the chosen bodies', 'new-meetings-bmlt'); ?></label>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="new_meetings_days"><?php esc_html_e('New window (days)', 'new-meetings-bmlt'); ?></label></th>
                <td>
                    <input type="number" min="1" max="365" class="small-text" id="new_meetings_days" name="<?php echo esc_attr($name); ?>[days]" value="<?php echo esc_attr((string) $o['days']); ?>">
                    <p class="description"><?php esc_html_e('How many days after its first publish a meeting stays new.', 'new-meetings-bmlt'); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="new_meetings_dormancy"><?php esc_html_e('Dormancy period (months)', 'new-meetings-bmlt'); ?></label></th>
                <td>
                    <input type="number" min="1" max="60" class="small-text" id="new_meetings_dormancy" name="<?php echo esc_attr($name); ?>[dormancy_months]" value="<?php echo esc_attr((string) $o['dormancy_months']); ?>">
                    <p class="description"><?php esc_html_e('A meeting republished after being unpublished this long counts as new.', 'new-meetings-bmlt'); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="new_meetings_limit"><?php esc_html_e('Max meetings in widget', 'new-meetings-bmlt'); ?></label></th>
                <td>
                    <input type="number" min="0" max="100" class="small-text" id="new_meetings_limit" name="<?php echo esc_attr($name); ?>[limit]" value="<?php echo esc_attr((string) $o['limit']); ?>">
                    <p class="description"><?php esc_html_e('0 shows all of them.', 'new-meetings-bmlt'); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="new_meetings_page_id"><?php esc_html_e('New meetings page', 'new-meetings-bmlt'); ?></label></th>
                <td>
                    <?php
                    // wp_dropdown_pages() returns escaped markup.
                    echo $view['page_dropdown']; // phpcs:ignore
                    ?>
                    <p class="description"><?php esc_html_e('The widget\'s "See all" link points here. A published page.', 'new-meetings-bmlt'); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="new_meetings_cache_minutes"><?php esc_html_e('Cache duration (minutes)', 'new-meetings-bmlt'); ?></label></th>
                <td>
                    <input type="number" min="5" max="1440" class="small-text" id="new_meetings_cache_minutes" name="<?php echo esc_attr($name); ?>[cache_minutes]" value="<?php echo esc_attr((string) $o['cache_minutes']); ?>">
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="new_meetings_badge_text"><?php esc_html_e('Badge text', 'new-meetings-bmlt'); ?></label></th>
                <td>
                    <input type="text" maxlength="30" class="regular-text" id="new_meetings_badge_text" name="<?php echo esc_attr($name); ?>[badge_text]" value="<?php echo esc_attr($o['badge_text']); ?>">
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="new_meetings_empty_text"><?php esc_html_e('Empty text', 'new-meetings-bmlt'); ?></label></th>
                <td>
                    <input type="text" class="large-text" id="new_meetings_empty_text" name="<?php echo esc_attr($name); ?>[empty_text]" value="<?php echo esc_attr($o['empty_text']); ?>">
                    <p class="description"><?php esc_html_e('Shown when there are no new meetings. Write {days} for the number of days, for example "No new meetings in the last {days} days". Blank: "No new meetings in the last N days".', 'new-meetings-bmlt'); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="new_meetings_show_area"><?php esc_html_e('Show area name', 'new-meetings-bmlt'); ?></label></th>
                <td>
                    <select id="new_meetings_show_area" name="<?php echo esc_attr($name); ?>[show_area]">
                        <option value="auto"<?php selected($o['show_area'], 'auto'); ?>><?php esc_html_e('Automatic: only when the list covers child bodies', 'new-meetings-bmlt'); ?></option>
                        <option value="1"<?php selected($o['show_area'], '1'); ?>><?php esc_html_e('Always', 'new-meetings-bmlt'); ?></option>
                        <option value="0"<?php selected($o['show_area'], '0'); ?>><?php esc_html_e('Never', 'new-meetings-bmlt'); ?></option>
                    </select>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('Repeated meetings', 'new-meetings-bmlt'); ?></th>
                <td>
                    <input type="hidden" name="<?php echo esc_attr($name); ?>[combine]" value="0">
                    <label><input type="checkbox" name="<?php echo esc_attr($name); ?>[combine]" value="1"<?php checked((int) $o['combine'], 1); ?>> <?php esc_html_e('Show the same meeting on different days as one meeting', 'new-meetings-bmlt'); ?></label>
                    <p class="description"><?php esc_html_e('For a daily meeting that was entered seven times: the list shows it once, with "Daily" or its days. The name, time, length, place and online link must be the same. The combine shortcode attribute overrides this.', 'new-meetings-bmlt'); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('Meeting popup', 'new-meetings-bmlt'); ?></th>
                <td>
                    <input type="hidden" name="<?php echo esc_attr($name); ?>[popup]" value="0">
                    <label><input type="checkbox" name="<?php echo esc_attr($name); ?>[popup]" value="1"<?php checked((int) $o['popup'], 1); ?>> <?php esc_html_e('Clicking a meeting in the compact list opens a popup with its details', 'new-meetings-bmlt'); ?></label>
                    <p class="description"><?php esc_html_e('The popup shows the time, address, directions and online meeting link, with a link to the full details page when crouton is active. Off: the meeting name links to the details page. The popup shortcode attribute overrides this.', 'new-meetings-bmlt'); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="new_meetings_compact_template"><?php esc_html_e('Compact template', 'new-meetings-bmlt'); ?></label></th>
                <td>
                    <textarea id="new_meetings_compact_template" class="large-text code" rows="6" name="<?php echo esc_attr($name); ?>[compact_template]"><?php echo esc_textarea($o['compact_template']); ?></textarea>
                    <p class="description">
                        <?php esc_html_e('HTML for each meeting in the widget, inside its <li>. Blank uses the built-in layout. Tokens:', 'new-meetings-bmlt'); ?>
                        <?php foreach ($view['tokens'] as $token => $label) : ?>
                            <code title="<?php echo esc_attr($label); ?>">{{<?php echo esc_html($token); ?>}}</code>
                        <?php endforeach; ?>
                        <?php esc_html_e('or any BMLT field key.', 'new-meetings-bmlt'); ?>
                    </p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="new_meetings_custom_css"><?php esc_html_e('Custom CSS', 'new-meetings-bmlt'); ?></label></th>
                <td>
                    <textarea id="new_meetings_custom_css" class="large-text code" rows="6" name="<?php echo esc_attr($name); ?>[custom_css]"><?php echo esc_textarea($o['custom_css']); ?></textarea>
                    <p class="description"><?php esc_html_e('Added to the pages that show the widget. It can\'t contain "<".', 'new-meetings-bmlt'); ?></p>
                </td>
            </tr>
        </table>
        <?php submit_button(); ?>
    </form>

    <hr>
    <h2><?php esc_html_e('Status', 'new-meetings-bmlt'); ?></h2>
    <?php include $view['status_panel_template']; ?>

    <form method="post" action="<?php echo esc_url($view['refresh_action']); ?>">
        <input type="hidden" name="action" value="new_meetings_refresh">
        <?php wp_nonce_field('new_meetings_refresh'); ?>
        <p>
            <?php submit_button(__('Refresh now', 'new-meetings-bmlt'), 'secondary', 'new_meetings_refresh_submit', false); ?>
            <span class="description"><?php esc_html_e('Clears the cached lists and works out the new meetings again.', 'new-meetings-bmlt'); ?></span>
        </p>
    </form>
</div>
