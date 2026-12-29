<?php
if (!defined('ABSPATH')) { exit; }

const C365_SPECIAL_MAX_PRIORITY = 999;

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

function c365_special_has_departure_on($timestamp) {
    $slots = get_posts(array(
        'post_type' => 'c365_special_slot', 'post_status' => 'private', 'numberposts' => -1,
        'meta_key' => '_c365_date', 'meta_value' => c365_date('Y-m-d', $timestamp) . 'T', 'meta_compare' => 'LIKE',
    ));
    foreach ($slots as $slot) {
        $event = (int) $slot->post_parent;
        if (!$event || get_post_type($event) !== 'c365_special' || get_post_status($event) !== 'private') { continue; }
        $settings = c365_special_settings($event);
        if (isset($settings['slots'][$slot->ID])) { return true; }
    }
    return false;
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
            'start' => $start, 'arrival' => $time,
            'invite_only' => !empty($slot['invite_code']),
            'remaining' => array_sum($seats), 'group_limit' => $seats ? max($seats) : 0);
    }
    return $slots;
}

function c365_special_short_code($code) {
    return (bool) preg_match('/^C365[0-9]{2}$/D', $code);
}

function c365_special_issue_code($reserved_codes) {
    $available = array();
    for ($suffix = 0; $suffix < 100; $suffix++) {
        $code = sprintf('C365%02d', $suffix);
        if (!isset($reserved_codes[$code])) { $available[] = $code; }
    }
    return $available ? $available[random_int(0, count($available) - 1)] : null;
}

/** Called under the booking lock so both reservation endpoints share the failed-attempt count. */
function c365_special_check_code($event, $slot, $submitted) {
    $code = $slot['invite_code'] ?? '';
    if ($code === '') { return true; }
    $invalid = new WP_Error('special_code', 'この出航枠の特別予約コードを確認してください。', 403);
    $submitted = is_string($submitted) ? strtoupper(trim($submitted)) : '';
    if ($submitted === '') { return $invalid; }
    if (!c365_special_short_code($code)) { return hash_equals($code, $submitted) ? true : $invalid; }

    $address = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $key = 'c365_code_' . hash_hmac('sha256', $event . ':' . $code . ':' . $address, wp_salt('nonce'));
    $failures = (int) get_transient($key);
    if ($failures >= 5) {
        return new WP_Error('rate', 'コードの入力回数が上限に達しました。15分ほどおいて再度お試しください。', 429);
    }
    if (hash_equals($code, $submitted)) {
        if ($failures) { delete_transient($key); }
        return true;
    }
    set_transient($key, $failures + 1, 15 * MINUTE_IN_SECONDS);
    return $invalid;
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
    $preferred = $booking ? (int) $booking->vessel_id : null;
    $selected = null;
    $best_priority = null;
    ksort($seats);
    asort($seats, SORT_NUMERIC);
    foreach ($seats as $vessel => $remaining) {
        if ($remaining < $passengers) { continue; }
        $priority = $slot['priorities'][$vessel] ?? C365_SPECIAL_MAX_PRIORITY;
        if ($best_priority === null || $priority < $best_priority || ($priority === $best_priority && $vessel === $preferred)) {
            $selected = $vessel;
            $best_priority = $priority;
        }
    }
    return $selected;
}

add_action('admin_menu', function () {
    $screen = add_submenu_page('cruise-bookings', '特別イベント', '特別イベント', 'manage_options', 'cruise-special-events', 'c365_special_admin');
    if ($screen) {
        add_action('load-' . $screen, function () {
            wp_enqueue_style('c365-special-schedule', C365_BOOKING_URL . 'assets/admin-special-schedule.css', array(), C365_BOOKING_VERSION);
            wp_enqueue_script('c365-special-schedule', C365_BOOKING_URL . 'assets/admin-special-schedule.js', array(), C365_BOOKING_VERSION, true);
        });
    }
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
    $vessels = array();
    foreach (get_posts(array('post_type' => 'c365_vessel', 'post_status' => 'publish', 'numberposts' => -1, 'orderby' => 'title', 'order' => 'ASC')) as $vessel) {
        $vessels[$vessel->ID] = get_the_title($vessel);
    }
    $departures = array();
    foreach ($settings['slots'] as $slot_id => $slot) {
        $date_time = explode('T', get_post_meta($slot_id, '_c365_date', true), 2);
        $departures[] = array('date' => $date_time[0], 'time' => $date_time[1] ?? '',
            'minutes' => $slot['minutes'], 'vessels' => c365_special_slot_vessels($slot),
            'priorities' => $slot['priorities'] ?? array(), 'invite_code' => $slot['invite_code'] ?? '');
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
        <?php $url = c365_special_url($id, $settings['invite']); ?>
        <div class="c365-invitation">
            <h3><label for="c365-invitation">グループ共有URL</label></h3>
            <input id="c365-invitation" class="large-text" type="url" readonly value="<?php echo esc_attr($url); ?>">
            <p>全開催日で共通のURLです。参加者はこのページから希望日を選べます。</p>
            <div class="c365-invitation-actions">
                <button type="button" class="button" data-c365-copy-url>URLをコピー</button>
                <?php if ($settings['enabled']) : ?>
                    <a class="button" href="<?php echo esc_url($url); ?>" target="_blank" rel="noopener noreferrer">予約ページを開く</a>
                <?php else : ?>
                    <span>受付停止中</span>
                <?php endif; ?>
                <span role="status" data-c365-copy-status></span>
            </div>
        </div>
    <?php endif; ?>
    <form id="c365-special-event" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="vc-admin-form">
        <?php wp_nonce_field('c365_save_special_' . $id); ?>
        <input type="hidden" name="action" value="c365_save_special">
        <input type="hidden" name="special" value="<?php echo esc_attr($id); ?>">
        <input type="hidden" name="revision" value="<?php echo esc_attr($settings['revision']); ?>">
        <label>イベント名 <input name="title" type="text" maxlength="160" required value="<?php echo esc_attr($settings['title']); ?>"></label>
        <label>案内文 <textarea name="description" rows="5" maxlength="6000"><?php echo esc_textarea($settings['description']); ?></textarea></label>
        <label>運営用料金（1名あたり・税込・円） <input name="price" type="number" min="0" max="1000000" required value="<?php echo esc_attr($settings['price']); ?>"></label>
        <?php require C365_BOOKING_PATH . 'templates/admin-special-schedule.php'; ?>
        <label><input name="enabled" type="checkbox" value="1" <?php checked($settings['enabled']); ?>> 特別イベントの予約受付を有効にする</label>
        <?php if ($settings['invite']) : ?>
            <label><input name="rotate" type="checkbox" value="1"> 共有用URLを再発行する（以前のURLは無効になります）</label>
        <?php endif; ?>
        <?php submit_button('保存', 'primary', 'submit', true, array('disabled' => 'disabled')); ?>
    </form></div>
    <?php
}

function c365_special_parse_schedule($input) {
    $rows = json_decode($input);
    if (!is_array($rows)) { return new WP_Error('schedule', 'スケジュールを確認してください。'); }
    if (count($rows) > 120) { return new WP_Error('schedule', '出航枠は120件まで登録できます。'); }
    $slots = array();
    foreach ($rows as $index => $row) {
        $day = $row->date ?? null;
        $time = $row->time ?? null;
        $duration = $row->minutes ?? null;
        $boats = $row->vessels ?? null;
        $number = $index + 1;
        if (!is_string($day) || !preg_match('/^[2-9][0-9]{3}-[0-9]{2}-[0-9]{2}$/D', $day) || !c365_read_departure_date($day)
            || !is_string($time) || !preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $time)
            || !is_string($duration) || !ctype_digit($duration) || (int) $duration < 1 || (int) $duration > 1440) {
            return new WP_Error('schedule', sprintf('%d番目の出航枠の日時と所要時間を確認してください。', $number));
        }
        $date = $day . 'T' . $time;
        if (isset($slots[$date])) {
            return new WP_Error('schedule', sprintf('%d番目の出航日時は登録済みです。同時に出る船は1つの出航枠に追加してください。', $number));
        }
        if (!is_array($boats) || !$boats) {
            return new WP_Error('schedule', sprintf('%d番目の出航枠に船を追加してください。', $number));
        }
        $capacities = array();
        $priorities = array();
        foreach ($boats as $boat) {
            $vessel = $boat->id ?? null;
            $capacity = $boat->capacity ?? null;
            $priority = $boat->priority ?? (string) C365_SPECIAL_MAX_PRIORITY;
            if (!is_string($vessel) || !preg_match('/^(?:0|[1-9][0-9]{0,17})$/D', $vessel)
                || ($vessel !== '0' && get_post_type((int) $vessel) !== 'c365_vessel')
                || !is_string($capacity) || !ctype_digit($capacity) || (int) $capacity < 1 || (int) $capacity > 999) {
                return new WP_Error('schedule', sprintf('%d番目の出航枠の船舶と定員を確認してください。', $number));
            }
            if (!is_string($priority) || !ctype_digit($priority) || (int) $priority > C365_SPECIAL_MAX_PRIORITY) {
                return new WP_Error('schedule', sprintf('%d番目の出航枠の優先度は0〜%dの整数で入力してください。', $number, C365_SPECIAL_MAX_PRIORITY));
            }
            if (isset($capacities[$vessel]) || ($vessel === '0' && count($boats) !== 1)) {
                return new WP_Error('schedule', sprintf('%d番目の出航枠では、同じ船の重複登録や「船舶未指定」と他の船の併用はできません。', $number));
            }
            $capacities[$vessel] = (int) $capacity;
            $priorities[$vessel] = (int) $priority;
        }
        $invite_only = ($row->invite_only ?? false) === true;
        $custom_code = '';
        if ($invite_only) {
            $submitted = $row->custom_code ?? '';
            $custom_code = is_string($submitted) ? strtoupper(trim($submitted)) : null;
            if ($custom_code !== '' && ($custom_code === null || !c365_special_short_code($custom_code))) {
                return new WP_Error('schedule', sprintf('%d番目の出航枠の特別予約コードはC365に数字2桁を続けて入力してください。', $number));
            }
        }
        $slots[$date] = array('minutes' => (int) $duration, 'vessels' => $capacities, 'priorities' => $priorities,
            'invite_only' => $invite_only, 'rotate_code' => ($row->rotate_code ?? false) === true, 'custom_code' => $custom_code);
    }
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
    $schedule = $input['schedule_form'] ?? null;
    if (!$title || !ctype_digit($price) || (int) $price > 1000000 || !is_string($schedule) || strlen($schedule) > 120000) {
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
        $reserved_codes = array();
        foreach ($schedule as $date => $slot) {
            if (!$slot['invite_only']) { continue; }
            $previous_code = $previous['slots'][$slots[$date] ?? 0]['invite_code'] ?? '';
            if ($previous_code !== '') { $reserved_codes[$previous_code] = true; }
            if ($slot['custom_code'] !== '') { $reserved_codes[$slot['custom_code']] = true; }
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
            if ($slot['invite_only']) {
                $code = $previous['slots'][$slot_id]['invite_code'] ?? '';
                if ($slot['custom_code'] !== '') {
                    $code = $slot['custom_code'];
                } elseif ($code === '' || $slot['rotate_code']) {
                    $code = c365_special_issue_code($reserved_codes);
                    if ($code === null) { return new WP_Error('schedule', '自動発行できる特別予約コードがありません。コードを指定してください。'); }
                    $reserved_codes[$code] = true;
                }
                $slot['invite_code'] = $code;
            }
            unset($slot['invite_only'], $slot['rotate_code'], $slot['custom_code']);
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
