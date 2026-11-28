<?php
/**
 * The built-in compact list item (one meeting). Included by NewMeetings\Render\CompactList.
 *
 * @var array<string, string> $item name, url, weekday, time, place, area, since: plain values, escaped here.
 */

defined('ABSPATH') || exit;

?>
<li class="new-meetings-item">
    <span class="new-meetings-name">
        <?php if ($item['url'] !== '') : ?>
            <a href="<?php echo esc_url($item['url']); ?>"><?php echo esc_html($item['name']); ?></a>
        <?php else : ?>
            <?php echo esc_html($item['name']); ?>
        <?php endif; ?>
    </span>
    <?php if ($item['weekday'] !== '' || $item['time'] !== '') : ?>
        <span class="new-meetings-when"><?php echo esc_html(trim($item['weekday'] . ' ' . $item['time'])); ?></span>
    <?php endif; ?>
    <?php if ($item['place'] !== '') : ?>
        <span class="new-meetings-where"><?php echo esc_html($item['place']); ?></span>
    <?php endif; ?>
    <?php if ($item['area'] !== '') : ?>
        <span class="new-meetings-area"><?php echo esc_html($item['area']); ?></span>
    <?php endif; ?>
    <span class="new-meetings-since"><?php echo esc_html($item['since']); ?></span>
</li>
