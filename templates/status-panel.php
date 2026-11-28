<?php

/**
 * The read-only status panel for the default list. Included from settings-page.php.
 *
 * @var array<string, mixed> $status
 */

defined('ABSPATH') || exit;

$yesNo = static fn (bool $v): string => $v ? __('Yes', 'new-meetings-bmlt') : __('No', 'new-meetings-bmlt');
?>
<?php if (!$status['configured']) : ?>
    <p><?php esc_html_e('Set a root server and a service body to see the status.', 'new-meetings-bmlt'); ?></p>
<?php elseif (!$status['has_refresh'] && $status['last_error'] === '') : ?>
    <p><?php esc_html_e('No refresh yet. The first one runs when a page that shows the list is viewed, or when you press Refresh now.', 'new-meetings-bmlt'); ?></p>
<?php else : ?>
    <table class="widefat striped new-meetings-status" style="max-width:40em">
        <tbody>
        <?php if ($status['has_refresh']) : ?>
            <tr><th scope="row"><?php esc_html_e('Last refresh', 'new-meetings-bmlt'); ?></th><td><?php echo esc_html($status['last_refresh']); ?></td></tr>
            <tr><th scope="row"><?php esc_html_e('New meetings found', 'new-meetings-bmlt'); ?></th><td><?php echo esc_html((string) $status['found']); ?></td></tr>
            <tr><th scope="row"><?php esc_html_e('Aggregator server', 'new-meetings-bmlt'); ?></th><td><?php echo esc_html($yesNo($status['aggregator'])); ?></td></tr>
            <?php if (!$status['aggregator']) : ?>
                <tr><th scope="row"><?php esc_html_e('Earliest new ID', 'new-meetings-bmlt'); ?></th><td><?php echo $status['earliest_new_id'] === null ? '&ndash;' : esc_html((string) $status['earliest_new_id']); ?></td></tr>
                <tr><th scope="row"><?php esc_html_e('Query bodies', 'new-meetings-bmlt'); ?></th><td><?php echo $status['query_bodies'] === [] ? '&ndash;' : esc_html(implode(', ', $status['query_bodies'])); ?></td></tr>
            <?php endif; ?>
            <tr><th scope="row"><?php esc_html_e('Change-log cap per meeting', 'new-meetings-bmlt'); ?></th><td><?php echo $status['cap'] === null ? '&ndash;' : esc_html($status['cap'] === 0 ? __('unlimited', 'new-meetings-bmlt') : (string) $status['cap']); ?></td></tr>
            <tr><th scope="row"><?php esc_html_e('Days started from the change log', 'new-meetings-bmlt'); ?></th><td><?php echo $status['bootstrapped'] === [] ? '&ndash;' : esc_html(implode(', ', $status['bootstrapped'])); ?></td></tr>
            <?php if (($status['unknown_services'] ?? '') !== '') : ?>
                <tr class="new-meetings-unknown-services"><th scope="row"><?php esc_html_e('Warning', 'new-meetings-bmlt'); ?></th><td><?php echo esc_html($status['unknown_services']); ?></td></tr>
            <?php endif; ?>
            <?php if ($status['truncated'] !== []) : ?>
                <tr><th scope="row"><?php esc_html_e('Meetings with a cut-off history', 'new-meetings-bmlt'); ?></th><td><?php echo esc_html(implode(', ', $status['truncated'])); ?></td></tr>
            <?php endif; ?>
        <?php endif; ?>
            <tr>
                <th scope="row"><?php esc_html_e('Last error', 'new-meetings-bmlt'); ?></th>
                <td>
                    <?php if ($status['last_error'] === '') : ?>
                        <?php esc_html_e('None', 'new-meetings-bmlt'); ?>
                    <?php else : ?>
                        <?php echo esc_html($status['last_error']); ?> (<?php echo esc_html($status['last_error_at']); ?>)
                    <?php endif; ?>
                </td>
            </tr>
        </tbody>
    </table>
<?php endif; ?>
