<?php
if (!defined('ABSPATH')) { exit; }

add_action('init', function () {
    foreach (array('c365_special', 'c365_special_slot') as $type) {
        register_post_type($type, array('public' => false, 'rewrite' => false, 'query_var' => false));
    }
});

function c365_special_settings($event) {
    return (array) get_post_meta($event, '_c365_special_settings', true) + array(
        'title' => '', 'description' => '', 'price' => 0, 'enabled' => false,
        'invite' => '', 'slots' => array(), 'revision' => 0,
    );
}

function c365_special_url($event, $token) {
    $invite = $event . '/' . $token;
    return get_option('permalink_structure') ? home_url('/special-cruise/' . $invite . '/')
        : add_query_arg('c365_invite', $invite, home_url('/'));
}

function c365_special_find($invite) {
    if (!is_string($invite) || !preg_match('~^([1-9][0-9]{0,17})/([a-zA-Z0-9]{40})$~D', $invite, $parts)) { return null; }
    $id = (int) $parts[1];
    if (get_post_type($id) !== 'c365_special' || get_post_status($id) !== 'private') { return null; }
    $settings = c365_special_settings($id);
    if (!$settings['enabled'] || !hash_equals($settings['invite'], $parts[2])) { return null; }
    return array('id' => $id, 'settings' => $settings);
}

add_filter('query_vars', function ($vars) {
    $vars[] = 'c365_invite';
    $vars[] = 'c365_manage';
    return $vars;
});
add_action('parse_request', function ($wp) {
    if (preg_match('~^special-cruise/(.*)$~D', $wp->request, $parts)) {
        $wp->query_vars['c365_invite'] = rtrim($parts[1], '/');
        unset($wp->query_vars['c365_manage']);
    } elseif (preg_match('~^special-booking/(.*)$~D', $wp->request, $parts)) {
        $wp->query_vars['c365_manage'] = rtrim($parts[1], '/');
        unset($wp->query_vars['c365_invite']);
    }
});
function c365_special_private_headers() {
    if (!defined('DONOTCACHEPAGE')) { define('DONOTCACHEPAGE', true); }
    nocache_headers();
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    header('Referrer-Policy: no-referrer');
}
add_action('template_redirect', function () {
    $invite = get_query_var('c365_invite', null);
    if ($invite === null) { return; }
    c365_special_private_headers();
    $event = c365_special_find($invite);
    if (!$event) {
        wp_die('この予約ページは利用できません。', '予約ページ', array('response' => 404));
    }
    status_header(200);
    $settings = $event['settings'];
    $slots = c365_site_ready(true) ? c365_special_slot_choices($settings) : array();
    require C365_BOOKING_PATH . 'templates/special-event.php';
    exit;
}, -1);

function c365_special_slot_choices($settings, $exclude_booking = 0) {
    $slots = array();
    foreach ($settings['slots'] as $id => $slot) {
        $start = c365_event_time($id);
        if ($start <= time() + 30 * MINUTE_IN_SECONDS) { continue; }
        $end = $start + $slot['minutes'] * MINUTE_IN_SECONDS;
        $time = c365_date(c365_date('Y-m-d', $start) === c365_date('Y-m-d', $end) ? 'H:i' : 'n月j日 H:i', $end);
        $seats = c365_special_seats_by_vessel($id, $start, $slot, $exclude_booking);
        $slots[$id] = array('label' => c365_date('Y年n月j日 H:i', $start) . '〜' . $time,
            'remaining' => array_sum($seats), 'group_limit' => $seats ? max($seats) : 0);
    }
    return $slots;
}

function c365_special_slot_vessels($slot) {
    return $slot['vessels'] ?? array(0 => $slot['capacity']);
}

function c365_special_slot_option($slot) {
    if (!$slot['remaining']) { return $slot['label'] . '（空席なし）'; }
    if ($slot['remaining'] === $slot['group_limit']) { return $slot['label'] . '（残り' . $slot['remaining'] . '名）'; }
    return $slot['label'] . '（残り' . $slot['remaining'] . '席・1組最大' . $slot['group_limit'] . '名）';
}

function c365_special_seats_by_vessel($id, $start, $slot, $exclude_booking = 0) {
    global $wpdb;
    $table = c365_table();
    $remaining = c365_special_slot_vessels($slot);
    $unassigned = isset($remaining[0]);
    foreach (array_keys($remaining) as $vessel) {
        if ($vessel && get_post_status($vessel) !== 'publish') { unset($remaining[$vessel]); }
    }
    if (!$remaining) { return array(); }
    $counts = $wpdb->get_results($wpdb->prepare(
        "SELECT r.event_id, r.vessel_id, SUM(r.passenger_count) AS booked
         FROM $table r INNER JOIN {$wpdb->posts} p ON p.ID=r.event_id AND p.post_type='c365_special_slot'
         WHERE r.id<>%d AND r.departure_at < %s AND r.arrival_at > %s
         AND (r.status IN ('reserved','paid','payment_processing','refund_pending') OR (r.status='pending_payment' AND r.expires_at >= %s))
         GROUP BY r.event_id, r.vessel_id",
        $exclude_booking, gmdate('Y-m-d H:i:s', $start + $slot['minutes'] * MINUTE_IN_SECONDS),
        gmdate('Y-m-d H:i:s', $start), gmdate('Y-m-d H:i:s')
    ));
    if ($wpdb->last_error) { return array(); }
    foreach ($counts as $count) {
        $vessel = (int) $count->vessel_id;
        $same_slot = (int) $count->event_id === $id;
        // An older reservation without a boat still reserves an unspecified boat for that sailing.
        if ((!$vessel && !$unassigned) || ($unassigned && !$same_slot)) { return array(); }
        if ($unassigned) { $vessel = 0; }
        if (!isset($remaining[$vessel])) { continue; }
        if (!$same_slot) {
            unset($remaining[$vessel]);
        } else {
            $remaining[$vessel] -= (int) $count->booked;
        }
    }
    return array_filter($remaining, static function ($seats) { return $seats > 0; });
}

function c365_special_assign_vessel($id, $start, $slot, $passengers, $booking = null) {
    $seats = c365_special_seats_by_vessel($id, $start, $slot, $booking->id ?? 0);
    $preferred = (int) ($booking->vessel_id ?? 0);
    if ($booking && ($seats[$preferred] ?? 0) >= $passengers) { return $preferred; }
    ksort($seats);
    asort($seats, SORT_NUMERIC);
    foreach ($seats as $vessel => $remaining) {
        if ($remaining >= $passengers) { return $vessel; }
    }
    return null;
}

add_action('admin_menu', function () {
    add_submenu_page('cruise-bookings', '特別イベント', '特別イベント', 'manage_options', 'cruise-special-events', 'c365_special_admin');
});

function c365_special_admin_url($id = 0) {
    return add_query_arg(array('page' => 'cruise-special-events', 'special' => $id), admin_url('admin.php'));
}

function c365_special_admin() {
    c365_admin_header('特別イベント');
    $id = isset($_GET['special']) && is_string($_GET['special']) ? absint($_GET['special']) : 0;
    if ($id && get_post_type($id) !== 'c365_special') {
        wp_die('特別イベントが見つかりません。', '', array('response' => 404));
    }
    $settings = c365_special_settings($id);
    $events = get_posts(array('post_type' => 'c365_special', 'post_status' => 'private', 'numberposts' => -1));
    $vessels = get_posts(array('post_type' => 'c365_vessel', 'post_status' => 'publish', 'numberposts' => -1, 'orderby' => 'title', 'order' => 'ASC'));
    $lines = array();
    foreach ($settings['slots'] as $slot_id => $slot) {
        $date = str_replace('T', ', ', get_post_meta($slot_id, '_c365_date', true));
        foreach (c365_special_slot_vessels($slot) as $vessel => $capacity) {
            $lines[] = $date . ', ' . $slot['minutes'] . ', ' . $capacity . ($vessel ? ', ' . $vessel : '');
        }
    }
    ?>
    <p><a class="button" href="<?php echo esc_url(c365_special_admin_url()); ?>">特別イベントを追加</a></p>
    <?php if ($events) : ?>
        <ul>
        <?php foreach ($events as $event) : $item = c365_special_settings($event->ID); ?>
            <li><a href="<?php echo esc_url(c365_special_admin_url($event->ID)); ?>" <?php echo $event->ID === $id ? 'aria-current="page"' : ''; ?>><?php echo esc_html($item['title']); ?></a>
                （<?php echo $item['enabled'] ? '受付中' : '停止中'; ?>）</li>
        <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <h2><?php echo $id ? 'イベントを編集' : 'イベントを追加'; ?></h2>
    <?php if ($settings['invite']) : ?>
        <p><label for="c365-invitation">共有用URL</label><br>
            <input id="c365-invitation" class="large-text" type="url" readonly value="<?php echo esc_attr(c365_special_url($id, $settings['invite'])); ?>"></p>
        <p>URLを知っている人は予約ページを開けます。共有先を変更するときは、下のチェック欄からURLを再発行できます。</p>
    <?php endif; ?>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="vc-admin-form">
        <?php wp_nonce_field('c365_save_special_' . $id); ?>
        <input type="hidden" name="action" value="c365_save_special">
        <input type="hidden" name="special" value="<?php echo esc_attr($id); ?>">
        <input type="hidden" name="revision" value="<?php echo esc_attr($settings['revision']); ?>">
        <label>イベント名 <input name="title" type="text" maxlength="160" required value="<?php echo esc_attr($settings['title']); ?>"></label>
        <label>案内文 <textarea name="description" rows="5" maxlength="6000"><?php echo esc_textarea($settings['description']); ?></textarea></label>
        <label>運営用料金（1名あたり・税込・円） <input name="price" type="number" min="0" max="1000000" required value="<?php echo esc_attr($settings['price']); ?>"></label>
        <label>出航スケジュール（日本時間）
            <textarea name="schedule" rows="8" maxlength="12000" aria-describedby="c365-schedule-format" placeholder="2027-06-05, 13:00, 45, 8, 123"><?php echo esc_textarea(implode("\n", $lines)); ?></textarea>
        </label>
        <p id="c365-schedule-format">船1隻につき1行で「開催日 YYYY-MM-DD, 出航時刻 HH:MM, 所要時間（分）, その船の定員（名）, 船舶ID」を入力してください。同時に出る船は日時と所要時間をそろえ、定員と船舶IDをそれぞれ入力します。</p>
        <p>登録済みの船舶ID</p>
        <?php if ($vessels) : ?>
            <ul><?php foreach ($vessels as $vessel) : ?>
                <li><?php echo esc_html($vessel->ID . ' — ' . get_the_title($vessel)); ?></li>
            <?php endforeach; ?></ul>
        <?php else : ?>
            <p>「使用船舶」から船を登録してください。</p>
        <?php endif; ?>
        <p>予約履歴のある枠は削除や所要時間の変更ができません。その枠で予約履歴のある船は取り外しや定員の削減ができません。</p>
        <label><input name="enabled" type="checkbox" value="1" <?php checked($settings['enabled']); ?>> 特別イベントの予約受付を有効にする</label>
        <?php if ($settings['invite']) : ?>
            <label><input name="rotate" type="checkbox" value="1"> 共有用URLを再発行する（以前のURLは無効になります）</label>
        <?php endif; ?>
        <?php submit_button('保存'); ?>
    </form></div>
    <?php
}

function c365_special_parse_schedule($input) {
    $lines = preg_split('/\R/', trim($input), -1, PREG_SPLIT_NO_EMPTY);
    $slots = array();
    foreach ($lines as $index => $line) {
        if (trim($line) === '') { continue; }
        $fields = array_map('trim', explode(',', $line));
        if (in_array(count($fields), array(4, 5), true) && preg_match('/^[2-9][0-9]{3}-[0-9]{2}-[0-9]{2}$/D', $fields[0])
            && preg_match('/^[0-9]{2}:[0-9]{2}$/D', $fields[1]) && ctype_digit($fields[2]) && ctype_digit($fields[3])) {
            $date = $fields[0] . 'T' . $fields[1];
            $start = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $date, c365_tokyo());
            $minutes = (int) $fields[2];
            $capacity = (int) $fields[3];
            $vessel = isset($fields[4]) ? (int) $fields[4] : 0;
            $valid_vessel = !isset($fields[4]) || (preg_match('/^[1-9][0-9]{0,17}$/D', $fields[4]) && get_post_type($vessel) === 'c365_vessel');
            $slot = $slots[$date] ?? array('minutes' => $minutes, 'vessels' => array());
            if ($start && $start->format('Y-m-d\TH:i') === $date && $valid_vessel
                && $minutes >= 1 && $minutes <= 1440 && $capacity >= 1 && $capacity <= 999
                && $slot['minutes'] === $minutes && !isset($slot['vessels'][$vessel])
                && ($vessel ? !isset($slot['vessels'][0]) : !$slot['vessels'])) {
                $slot['vessels'][$vessel] = $capacity;
                $slots[$date] = $slot;
                continue;
            }
        }
        return new WP_Error('schedule', sprintf('%d行目の日時・所要時間・定員・船舶IDを確認してください。同じ枠に同じ船は登録できません。', $index + 1));
    }
    if (count($slots) > 120) { return new WP_Error('schedule', '出航枠は120件まで登録できます。'); }
    ksort($slots);
    $end_by_vessel = array();
    $latest_end = 0;
    foreach ($slots as $date => $slot) {
        $start = (new DateTimeImmutable($date, c365_tokyo()))->getTimestamp();
        $end = $start + $slot['minutes'] * MINUTE_IN_SECONDS;
        foreach (array_keys($slot['vessels']) as $vessel) {
            $previous_end = $vessel ? max($end_by_vessel[$vessel] ?? 0, $end_by_vessel[0] ?? 0) : $latest_end;
            if ($start < $previous_end) { return new WP_Error('schedule', '同じ船の運航時間が重複しています。'); }
            $end_by_vessel[$vessel] = $end;
        }
        $latest_end = max($end, $latest_end);
    }
    return $slots;
}

add_action('admin_post_c365_save_special', function () {
    if (!current_user_can('manage_options')) { wp_die('権限がありません。', '', array('response' => 403)); }
    $id = is_string($_POST['special'] ?? null) ? absint($_POST['special']) : 0;
    check_admin_referer('c365_save_special_' . $id);
    $result = c365_special_save($id, wp_unslash($_POST));
    $notice = is_wp_error($result) ? $result->get_error_message() : '特別イベントの設定を保存しました。';
    set_transient('c365_notice_' . get_current_user_id(), $notice, 120);
    wp_safe_redirect(add_query_arg('c365_notice', 1, c365_special_admin_url(is_wp_error($result) ? $id : $result)));
    exit;
});

function c365_special_save($id, $input) {
    global $wpdb;
    $title = c365_string($input, 'title', 160);
    $description = is_string($input['description'] ?? null) ? sanitize_textarea_field(mb_substr($input['description'], 0, 6000)) : '';
    $price = c365_string($input, 'price', 12);
    $enabled = ($input['enabled'] ?? '') === '1';
    $schedule = $input['schedule'] ?? null;
    if (!$title || !ctype_digit($price) || (int) $price > 1000000 || !is_string($schedule) || strlen($schedule) > 12000) {
        return new WP_Error('input', 'イベント名・料金・スケジュールを確認してください。');
    }
    $schedule = c365_special_parse_schedule($schedule);
    if (is_wp_error($schedule)) { return $schedule; }
    if ($enabled && !$schedule) { return new WP_Error('schedule', '受付を始めるには出航枠を登録してください。'); }
    if (!c365_lock()) { return new WP_Error('busy', '予約処理が混み合っています。もう一度保存してください。'); }

    $created = array();
    $keep_created = false;
    try {
        if ($id && (get_post_type($id) !== 'c365_special' || get_post_status($id) !== 'private')) {
            return new WP_Error('event', '特別イベントが見つかりません。');
        }
        $previous = c365_special_settings($id);
        if ((string) $previous['revision'] !== ($input['revision'] ?? '')) {
            return new WP_Error('stale', '別の画面で設定が変更されました。最新の設定を開いて編集してください。');
        }
        $slots = array();
        $obsolete = array();
        foreach ($previous['slots'] as $slot_id => $slot) {
            $date = get_post_meta($slot_id, '_c365_date', true);
            $replacement = $schedule[$date] ?? null;
            $booked_vessels = $wpdb->get_col($wpdb->prepare('SELECT DISTINCT vessel_id FROM ' . c365_table()
                . " WHERE event_id=%d AND status<>'sandbox_deleted'", $slot_id));
            if ($wpdb->last_error) { return new WP_Error('save', '予約履歴を確認できませんでした。もう一度お試しください。'); }
            if ($booked_vessels) {
                if (!$replacement || $replacement['minutes'] !== $slot['minutes']) {
                    return new WP_Error('booked', '予約履歴のある枠は削除・所要時間の変更ができません。');
                }
                $old_vessels = c365_special_slot_vessels($slot);
                foreach ($booked_vessels as $vessel) {
                    if (!isset($replacement['vessels'][$vessel]) || $replacement['vessels'][$vessel] < ($old_vessels[$vessel] ?? 0)) {
                        return new WP_Error('booked', '予約履歴のある船は取り外し・定員の削減ができません。');
                    }
                }
            }
            if ($replacement) {
                $slots[$date] = $slot_id;
            } else {
                $obsolete[] = $slot_id;
            }
        }

        $error = new WP_Error('save', '設定を保存できませんでした。もう一度お試しください。');
        if (!$id) {
            $id = wp_insert_post(array('post_type' => 'c365_special', 'post_status' => 'private', 'post_title' => $title), true);
            if (is_wp_error($id) || !$id) { return $error; }
            $created[] = $id;
        }
        $saved_slots = array();
        foreach ($schedule as $date => $slot) {
            $slot_id = $slots[$date] ?? 0;
            if (!$slot_id) {
                $slot_id = wp_insert_post(array('post_type' => 'c365_special_slot', 'post_status' => 'private',
                    'post_parent' => $id, 'post_title' => $title), true);
                if (is_wp_error($slot_id) || !$slot_id) { return $error; }
                $created[] = $slot_id;
                if (!add_post_meta($slot_id, '_c365_date', $date, true)) { return $error; }
            }
            $saved_slots[$slot_id] = $slot;
        }
        $token = $previous['invite'];
        if (!$token || ($input['rotate'] ?? '') === '1') { $token = wp_generate_password(40, false, false); }
        $settings = array(
            'title' => $title, 'description' => $description, 'price' => (int) $price,
            'enabled' => $enabled, 'invite' => $token, 'slots' => $saved_slots, 'revision' => $previous['revision'] + 1,
        );
        if (!update_post_meta($id, '_c365_special_settings', wp_slash($settings))) { return $error; }
        $keep_created = true;
        foreach ($obsolete as $slot_id) { wp_delete_post($slot_id, true); }
        return $id;
    } finally {
        if (!$keep_created) {
            foreach (array_reverse($created) as $post_id) { wp_delete_post($post_id, true); }
        }
        c365_unlock();
    }
}
