<?php
if (!defined('ABSPATH')) { exit; }
$title = $settings['title'];
$css = add_query_arg('ver', C365_BOOKING_VERSION, C365_BOOKING_URL . 'assets/special-event.css');
$js = add_query_arg('ver', C365_BOOKING_VERSION, C365_BOOKING_URL . 'assets/special-event.js');
$hero = function_exists('cruise_event_image') ? cruise_event_image(0) : '';
$weekdays = array('日', '月', '火', '水', '木', '金', '土');
$days = array();
$first_available = null;
foreach ($slots as $id => $slot) {
    $date = c365_date('Y-m-d', $slot['start']);
    if (!isset($days[$date])) {
        $days[$date] = array('start' => $slot['start'], 'available' => false, 'slots' => array());
    }
    $days[$date]['slots'][$id] = $slot;
    if ($slot['group_limit']) {
        $first_available = $first_available ?? $date;
        $days[$date]['available'] = true;
    }
}
$selected_day = $first_available ?? array_key_first($days);
?>
<!doctype html>
<html lang="ja">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow, noarchive">
    <meta name="referrer" content="no-referrer">
    <title><?php echo esc_html($title); ?> | C365 CRUISE</title>
    <link rel="stylesheet" href="<?php echo esc_url($css); ?>">
    <script src="<?php echo esc_url($js); ?>" defer></script>
</head>
<body class="special-public">
    <header class="site-header"><span>C365 CRUISE</span></header>
    <main>
        <header class="special-hero">
            <?php if ($hero) : ?><img src="<?php echo esc_url($hero); ?>" alt="" fetchpriority="high"><?php endif; ?>
            <div class="special-hero-copy">
                <p>特別イベントの予約</p>
                <h1><?php echo esc_html($title); ?></h1>
            </div>
        </header>
        <div class="event event-public-shell">
            <?php if ($settings['description']) : ?><p class="description"><?php echo esc_html($settings['description']); ?></p><?php endif; ?>

            <section class="panel" aria-labelledby="reserve-title">
                <h2 id="reserve-title">乗船予約</h2>
                <?php if (!$days) : ?>
                    <p>現在、予約できる出航枠はありません。</p>
                <?php else : ?>
                    <p>希望する開催日と出航時刻を選んでください。日時は日本時間です。</p>
                    <noscript><p>予約には JavaScript を有効にしてください。</p></noscript>
                    <form id="event-booking" method="post"
                        data-invite="<?php echo esc_attr($invite); ?>"
                        data-session="<?php echo esc_url(rest_url('cruise/v1/session')); ?>"
                        data-reserve="<?php echo esc_url(rest_url('cruise/v1/special-reservations')); ?>">
                        <div class="special-picker">
                            <section class="special-days" aria-labelledby="special-days-title">
                                <h3 id="special-days-title">開催日</h3>
                                <div class="special-day-grid">
                                    <?php foreach ($days as $date => $day) :
                                        $weekday = $weekdays[(int) c365_date('w', $day['start'])];
                                        $active = $selected_day === $date;
                                        ?>
                                        <button type="button" class="special-day" data-event-day="<?php echo esc_attr($date); ?>"
                                            aria-controls="<?php echo esc_attr('special-times-' . $date); ?>" aria-pressed="<?php echo $active ? 'true' : 'false'; ?>">
                                            <span class="special-day-year"><?php echo esc_html(c365_date('Y年', $day['start'])); ?></span>
                                            <span class="special-day-number"><?php echo esc_html(c365_date('n/j', $day['start'])); ?> <span><?php echo esc_html($weekday); ?></span></span>
                                            <span class="special-day-status"><?php echo $day['available'] ? '空席あり' : '満席'; ?></span>
                                        </button>
                                    <?php endforeach; ?>
                                </div>
                            </section>

                            <section class="special-times" aria-labelledby="special-times-title">
                                <h3 id="special-times-title">出航時刻</h3>
                                <?php foreach ($days as $date => $day) :
                                    $active = $selected_day === $date;
                                    ?>
                                    <fieldset class="special-time-list"
                                        id="<?php echo esc_attr('special-times-' . $date); ?>"
                                        data-event-times="<?php echo esc_attr($date); ?>" <?php echo $active ? '' : 'hidden disabled'; ?>>
                                        <legend><?php echo esc_html(c365_date('Y年n月j日', $day['start']) . '（' . $weekdays[(int) c365_date('w', $day['start'])] . '）'); ?></legend>
                                        <?php foreach ($day['slots'] as $id => $slot) : ?>
                                            <label class="special-time" <?php if (!$slot['group_limit']) { echo 'data-sold-out'; } ?>>
                                                <input type="radio" name="event" value="<?php echo esc_attr($id); ?>"
                                                    data-invite-only="<?php echo $slot['invite_only'] ? '1' : '0'; ?>"
                                                    data-group-limit="<?php echo esc_attr($slot['group_limit']); ?>" <?php disabled($slot['group_limit'], 0); ?> required>
                                                <span class="special-time-clock">
                                                    <strong><?php echo esc_html(c365_date('H:i', $slot['start'])); ?></strong>
                                                    <span>〜 <?php echo esc_html($slot['arrival']); ?></span>
                                                </span>
                                                <span class="special-time-seats"><?php
                                                    echo esc_html($slot['group_limit']
                                                        ? sprintf('残り%d席・1組最大%d名', $slot['remaining'], $slot['group_limit'])
                                                        : '満席');
                                                ?><?php if ($slot['invite_only']) : ?>
                                                    <span class="special-time-invite">特別ご招待枠</span>
                                                <?php endif; ?></span>
                                            </label>
                                        <?php endforeach; ?>
                                    </fieldset>
                                <?php endforeach; ?>
                            </section>
                        </div>
                        <div class="special-event-details" data-event-details hidden>
                            <h3>お客様情報</h3>
                            <label class="special-code-field" data-special-code hidden>特別予約コード
                                <input name="special_code" type="text" maxlength="32" autocomplete="off" autocapitalize="characters" spellcheck="false" disabled>
                            </label>
                            <label class="special-passengers">乗船人数
                                <input name="passenger_count" type="number" inputmode="numeric" min="1" max="999" value="1" required>
                            </label>
                            <p>同じ予約の方は全員同じ船に乗船します。予約は出航30分前まで受け付けます。</p>
                            <fieldset class="special-contact">
                                <legend>代表者の連絡先</legend>
                                <label>お名前 <input name="name" autocomplete="name" maxlength="160" required></label>
                                <label>メールアドレス <input type="email" name="email" autocomplete="email" maxlength="254" required></label>
                                <label>電話番号 <input type="tel" name="phone" autocomplete="tel" maxlength="24" required></label>
                            </fieldset>
                            <div class="honeypot" aria-hidden="true"><label>ウェブサイト <input name="website" tabindex="-1" autocomplete="off"></label></div>
                            <p>集合は出航30分前までに C365（横浜市中区福富町西通44-2）へお越しください。</p>
                            <details>
                                <summary>予約・キャンセル条件</summary>
                                <p><?php echo esc_html(c365_policy_text()); ?></p>
                                <p>予約内容の確認・変更・キャンセルは、予約確認メールに記載の専用リンクからお手続きください。</p>
                            </details>
                            <label class="check"><input type="checkbox" name="age_confirmed" required> 乗船する全員が小学生以上（6歳以上）です。</label>
                            <label class="check"><input type="checkbox" name="consent" required>
                                <span>予約・キャンセル条件と <a href="<?php echo esc_url(c365_form_page_url('privacy-policy')); ?>" target="_blank" rel="noopener noreferrer">プライバシーポリシー</a>を確認し、同意します。</span>
                            </label>
                            <button class="special-submit" type="submit" disabled>予約を確定する</button>
                        </div>
                    </form>
                <?php endif; ?>
                <p id="event-status" role="status" aria-live="polite" tabindex="-1"></p>
            </section>
            <footer><a href="<?php echo esc_url(c365_form_page_url('commercial-disclosure')); ?>">運営事業者情報</a></footer>
        </div>
    </main>
</body>
</html>
