<?php
if (!defined('ABSPATH')) { exit; }
$title = $settings['title'];
$available = array_filter($slots, function ($slot) { return $slot['remaining'] > 0; });
$css = add_query_arg('ver', C365_BOOKING_VERSION, C365_BOOKING_URL . 'assets/special-event.css');
$js = add_query_arg('ver', C365_BOOKING_VERSION, C365_BOOKING_URL . 'assets/special-event.js');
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
<body>
    <header class="site-header"><span>C365 CRUISE</span></header>
    <main class="event">
        <header class="event-header">
            <h1><?php echo esc_html($title); ?></h1>
            <?php if ($settings['description']) : ?><p class="description"><?php echo esc_html($settings['description']); ?></p><?php endif; ?>
        </header>

        <section class="panel" aria-labelledby="reserve-title">
            <h2 id="reserve-title">乗船予約</h2>
            <?php if (!$available) : ?>
                <p>現在、予約できる出航枠はありません。</p>
                <?php if ($slots) : ?><ul><?php foreach ($slots as $slot) : ?>
                    <li><?php echo esc_html($slot['label']); ?>（空席なし）</li>
                <?php endforeach; ?></ul><?php endif; ?>
            <?php else : ?>
                <p>日時は日本時間です。予約は出航30分前まで受け付けます。</p>
                <noscript><p>予約フォームを利用するには JavaScript を有効にしてください。</p></noscript>
                <form id="event-booking" method="post"
                    data-invite="<?php echo esc_attr($invite); ?>"
                    data-session="<?php echo esc_url(rest_url('cruise/v1/session')); ?>"
                    data-reserve="<?php echo esc_url(rest_url('cruise/v1/special-reservations')); ?>">
                    <div class="schedule">
                        <label>出航枠
                            <select name="event" required>
                                <option value="">出航日時を選択</option>
                                <?php foreach ($slots as $id => $slot) : ?>
                                    <option value="<?php echo esc_attr($id); ?>" data-remaining="<?php echo esc_attr($slot['remaining']); ?>" <?php disabled($slot['remaining'], 0); ?>><?php
                                        echo esc_html($slot['label'] . ($slot['remaining'] ? '（残り' . $slot['remaining'] . '名）' : '（空席なし）'));
                                    ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label>乗船人数 <input name="passenger_count" type="number" inputmode="numeric" min="1" max="999" value="1" required></label>
                    </div>
                    <fieldset>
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
                    <button type="submit" disabled>予約を確定する</button>
                </form>
            <?php endif; ?>
            <p id="event-status" role="status" aria-live="polite"></p>
        </section>
        <footer><a href="<?php echo esc_url(c365_form_page_url('commercial-disclosure')); ?>">運営事業者情報</a></footer>
    </main>
</body>
</html>
