<?php
if (!defined('ABSPATH')) { exit; }
$title = c365_departure_title($booking->event_id);
$css = add_query_arg('ver', C365_BOOKING_VERSION, C365_BOOKING_URL . 'assets/special-event.css');
$nonce = wp_create_nonce($nonce_action);
$departure = c365_date('Y年n月j日 H:i', strtotime($booking->departure_at . ' UTC'));
$arrival = c365_date('Y年n月j日 H:i', strtotime($booking->arrival_at . ' UTC'));
$vessel = c365_booking_vessel_name($booking);
$invite_targets = array_filter($slots, static function ($slot) { return $slot['invite_only'] && $slot['group_limit']; });
unset($invite_targets[$booking->event_id]);
?>
<!doctype html>
<html lang="ja">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow, noarchive">
    <meta name="referrer" content="no-referrer">
    <title>予約内容の確認 | C365 CRUISE</title>
    <link rel="stylesheet" href="<?php echo esc_url($css); ?>">
</head>
<body>
    <header class="site-header"><span>C365 CRUISE</span></header>
    <main class="event">
        <header class="event-header">
            <h1>予約内容の確認</h1>
            <p><?php echo esc_html($title); ?></p>
        </header>
        <section class="panel" aria-labelledby="booking-details">
            <h2 id="booking-details">予約情報</h2>
            <?php if ($error) : ?><p class="booking-error" role="alert"><?php echo esc_html($error); ?></p><?php endif; ?>
            <?php if ($notice) : ?><p role="status"><?php echo esc_html($notice); ?></p><?php endif; ?>
            <dl class="booking-details">
                <dt>予約番号</dt><dd><?php echo esc_html(c365_booking_number($booking)); ?></dd>
                <dt>状態</dt><dd><?php echo esc_html($booking->status === 'cancelled' ? 'キャンセル済み' : '予約確定'); ?></dd>
                <dt>出航（日本時間）</dt><dd><?php echo esc_html($departure); ?></dd>
                <dt>帰港（日本時間）</dt><dd><?php echo esc_html($arrival); ?></dd>
                <dt>乗船人数</dt><dd><?php echo esc_html($booking->passenger_count); ?>名</dd>
                <?php if ($vessel) : ?><dt>船舶</dt><dd><?php echo esc_html($vessel); ?></dd><?php endif; ?>
            </dl>
            <?php if (!$slots && $can_cancel) : ?>
                <p>出航枠・乗船人数の変更をご希望の場合は運営へお問い合わせください。</p>
            <?php elseif (!$slots && $booking->status !== 'cancelled') : ?>
                <p>この予約の変更・キャンセルは運営へお問い合わせください。</p>
            <?php endif; ?>
        </section>

        <?php if ($slots) : ?>
            <section class="panel" aria-labelledby="change-title">
                <h2 id="change-title">予約を変更する</h2>
                <form method="post" action="<?php echo esc_url($url); ?>">
                    <input type="hidden" name="c365_manage_nonce" value="<?php echo esc_attr($nonce); ?>">
                    <input type="hidden" name="revision" value="<?php echo esc_attr($revision); ?>">
                    <input type="hidden" name="manage_action" value="change">
                    <label>出航枠
                        <select name="departure" required>
                            <?php foreach ($slots as $id => $slot) : ?>
                            <option value="<?php echo esc_attr($id); ?>" <?php selected($id, (int) $booking->event_id); ?> <?php disabled($slot['remaining'], 0); ?>>
                                <?php echo esc_html(c365_special_slot_option($slot) . ($slot['invite_only'] ? '・特別ご招待枠' : '')); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>乗船人数 <input name="passengers" type="number" min="1" max="999" required value="<?php echo esc_attr($booking->passenger_count); ?>"></label>
                    <?php if ($invite_targets) : ?>
                        <label>特別予約コード（特別ご招待枠に変更する場合）
                            <input name="special_code" type="text" maxlength="32" autocomplete="off" autocapitalize="characters" spellcheck="false">
                        </label>
                    <?php endif; ?>
                    <button type="submit">変更を確定する</button>
                </form>
            </section>
        <?php endif; ?>

        <?php if ($can_cancel) : ?>
            <section class="panel" aria-labelledby="cancel-title">
                <h2 id="cancel-title">予約をキャンセルする</h2>
                <p><?php echo esc_html($booking->policy_text); ?></p>
                <form method="post" action="<?php echo esc_url($url); ?>">
                    <input type="hidden" name="c365_manage_nonce" value="<?php echo esc_attr($nonce); ?>">
                    <input type="hidden" name="revision" value="<?php echo esc_attr($revision); ?>">
                    <input type="hidden" name="manage_action" value="cancel">
                    <label class="check"><input name="confirm_cancel" type="checkbox" value="1" required> この予約をキャンセルします。</label>
                    <button type="submit">キャンセルを確定する</button>
                </form>
            </section>
        <?php endif; ?>

        <footer><a href="<?php echo esc_url('mailto:' . c365_contact_email()); ?>">運営へお問い合わせ</a></footer>
    </main>
</body>
</html>
