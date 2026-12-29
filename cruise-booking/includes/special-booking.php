<?php
if (!defined('ABSPATH')) { exit; }

function c365_special_manage_token($booking) {
    return hash_hmac('sha256', 'c365_special_manage:' . $booking->public_id . ':' . $booking->token_hash, wp_salt('auth'));
}

function c365_special_manage_url($booking) {
    $key = $booking->public_id . '/' . c365_special_manage_token($booking);
    return get_option('permalink_structure') ? home_url('/special-booking/' . $key . '/')
        : add_query_arg('c365_manage', $key, home_url('/'));
}

function c365_special_managed_booking($key) {
    global $wpdb;
    if (!is_string($key) || !preg_match('~^([a-f0-9-]{36})/([a-f0-9]{64})$~D', $key, $parts)) { return null; }
    $booking = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . c365_table() . ' WHERE public_id=%s', $parts[1]));
    if (!$booking || get_post_type($booking->event_id) !== 'c365_special_slot'
        || !hash_equals(c365_special_manage_token($booking), $parts[2])) {
        return null;
    }
    return $booking;
}

function c365_special_booking_revision($booking) {
    return hash('sha256', implode(':', array($booking->event_id, $booking->vessel_id ?? 0, $booking->passenger_count, $booking->status, $booking->updated_at)));
}

function c365_special_can_cancel($booking, DateTimeImmutable $now) {
    return $booking->payment_method === 'cash' && $booking->status === 'reserved'
        && $now->getTimestamp() < strtotime($booking->departure_at . ' UTC');
}

function c365_special_can_change($booking, $settings, DateTimeImmutable $now) {
    return $settings['enabled'] && c365_special_can_cancel($booking, $now)
        && $now->getTimestamp() + 30 * MINUTE_IN_SECONDS < strtotime($booking->departure_at . ' UTC')
        && c365_cancellation_fee($booking, $now, 'customer') === 0;
}

add_action('template_redirect', function () {
    $key = get_query_var('c365_manage', null);
    if ($key === null) { return; }
    c365_special_private_headers();
    if ((wp_get_environment_type() !== 'local' && !is_ssl()) || !($booking = c365_special_managed_booking($key))) {
        wp_die('この予約確認リンクは利用できません。', '予約確認', array('response' => 404));
    }

    $nonce_action = 'c365_manage_' . c365_special_manage_token($booking);
    $notice = '';
    $error = '';
    $status = 200;
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $nonce = $_POST['c365_manage_nonce'] ?? '';
        $result = is_string($nonce) && wp_verify_nonce(wp_unslash($nonce), $nonce_action)
            ? c365_special_manage_update($booking->id, wp_unslash($_POST))
            : new WP_Error('nonce', 'ページを開き直し、もう一度お試しください。', 403);
        if (is_wp_error($result)) {
            $error = $result->get_error_message();
            $status = $result->get_error_data() ?: 409;
        } else {
            $notice = $result;
        }
        $booking = c365_booking($booking->id);
    }

    status_header($status);
    $now = new DateTimeImmutable('now', c365_tokyo());
    $settings = c365_special_settings(wp_get_post_parent_id($booking->event_id));
    $slots = c365_special_can_change($booking, $settings, $now)
        ? c365_special_slot_choices($settings, $booking->id) : array();
    $can_cancel = c365_special_can_cancel($booking, $now);
    $url = c365_special_manage_url($booking);
    $revision = c365_special_booking_revision($booking);
    require C365_BOOKING_PATH . 'templates/special-booking.php';
    exit;
}, -1);

/** Keep the reservation and its email queue entries in the same transaction. */
function c365_special_commit(callable $write) {
    global $wpdb;
    $error = new WP_Error('save', '予約情報を保存できませんでした。もう一度お試しください。', 503);
    if ($wpdb->query('START TRANSACTION') === false) { return $error; }
    $committed = false;
    try {
        $result = $write();
        if (!$result || $wpdb->query('COMMIT') === false) { return $error; }
        $committed = true;
    } finally {
        if (!$committed) { $wpdb->query('ROLLBACK'); }
    }
    c365_schedule_mail_delivery();
    return $result;
}

function c365_special_insert_booking($row) {
    return c365_special_commit(function () use ($row) {
        global $wpdb;
        if (!$wpdb->insert(c365_table(), $row)) { return false; }
        $booking = c365_booking($wpdb->insert_id);
        if (!$booking || !c365_booking_notice($booking, false)) { return false; }
        c365_audit('reservation_created', $booking->id);
        return $booking;
    });
}

function c365_special_manage_update($id, $input) {
    global $wpdb;
    $action = $input['manage_action'] ?? '';
    $revision = $input['revision'] ?? '';
    if (!in_array($action, array('change', 'cancel'), true) || !is_string($revision)
        || ($action === 'cancel' && ($input['confirm_cancel'] ?? '') !== '1')) {
        return new WP_Error('input', '操作内容を確認してから送信してください。', 400);
    }
    if (!c365_lock()) { return new WP_Error('busy', '予約処理が混み合っています。もう一度お試しください。', 409); }
    try {
        $booking = c365_booking($id);
        $parent = $booking ? wp_get_post_parent_id($booking->event_id) : 0;
        if (!$parent || get_post_type($booking->event_id) !== 'c365_special_slot') {
            return new WP_Error('not_found', '予約を確認できませんでした。', 404);
        }
        if ($action === 'cancel' && $booking->status === 'cancelled') { return 'この予約はキャンセル済みです。'; }
        if (!hash_equals(c365_special_booking_revision($booking), $revision)) {
            return new WP_Error('stale', '予約情報が更新されました。現在の内容をご確認ください。');
        }
        $now = new DateTimeImmutable('now', c365_tokyo());
        if (!c365_special_can_cancel($booking, $now)) {
            return new WP_Error('closed', 'この予約はオンラインで変更・キャンセルできません。運営へお問い合わせください。');
        }

        $changes = array('updated_at' => $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
        if ($action === 'cancel') {
            $changes['status'] = 'cancelled';
            $changes['cancellation_fee'] = c365_cancellation_fee($booking, $now, 'customer');
            $label = '予約キャンセル';
        } else {
            $settings = c365_special_settings($parent);
            if (!c365_special_can_change($booking, $settings, $now)) {
                return new WP_Error('closed', '変更受付は終了しました。運営へお問い合わせください。');
            }
            $departure = $input['departure'] ?? '';
            $people = $input['passengers'] ?? '';
            if (!is_string($departure) || !ctype_digit($departure) || !is_string($people) || !ctype_digit($people)
                || (int) $people < 1 || (int) $people > 999) {
                return new WP_Error('input', '出航枠と乗船人数を確認してください。', 400);
            }
            $event = (int) $departure;
            $count = (int) $people;
            $slot = $settings['slots'][$event] ?? null;
            $start = $slot ? c365_event_time($event) : 0;
            if ($start <= $now->getTimestamp() + 30 * MINUTE_IN_SECONDS) {
                return new WP_Error('closed', 'この出航枠の受付は終了しました。');
            }
            if ($event !== (int) $booking->event_id) {
                $code_check = c365_special_check_code($event, $slot, $input['special_code'] ?? null);
                if (is_wp_error($code_check)) { return $code_check; }
            }
            if ($event === (int) $booking->event_id && $count === (int) $booking->passenger_count) {
                return '現在の予約内容に変更はありません。';
            }
            $vessel = c365_special_assign_vessel($event, $start, $slot, $count, $booking);
            if ($vessel === null) {
                return new WP_Error('full', '全員が同じ船に乗れる空席がありません。出航枠または人数をお選び直しください。');
            }
            $changes += array(
                'event_id' => $event, 'vessel_id' => $vessel, 'passenger_count' => $count,
                'departure_at' => gmdate('Y-m-d H:i:s', $start),
                'arrival_at' => gmdate('Y-m-d H:i:s', $start + $slot['minutes'] * MINUTE_IN_SECONDS),
                'amount' => intdiv((int) $booking->amount, max(1, (int) $booking->passenger_count)) * $count,
            );
            $label = '予約変更';
        }

        return c365_special_commit(function () use ($wpdb, $booking, $changes, $action, $label) {
            if ($wpdb->update(c365_table(), $changes, array('id' => $booking->id)) !== 1) { return false; }
            $updated = c365_booking($booking->id);
            if (!$updated || !c365_special_manage_notice($updated, $label)) { return false; }
            c365_audit('special_booking_' . ($action === 'cancel' ? 'cancelled' : 'changed'), $updated->id);
            return $action === 'cancel' ? '予約をキャンセルしました。' : '予約内容を変更しました。';
        });
    } finally {
        c365_unlock();
    }
}

function c365_special_manage_notice($booking, $label) {
    $title = c365_departure_title($booking->event_id);
    $subject = $label . '：' . $title;
    $body = implode("\n", array(
        $booking->customer_name . ' 様', '',
        $label . 'を受け付けました。', '予約番号：' . c365_booking_number($booking), 'イベント：' . $title,
        '出航：' . c365_date('Y年n月j日 H:i', strtotime($booking->departure_at . ' UTC')) . '（日本時間）',
        '乗船人数：' . $booking->passenger_count . '名',
        'お問い合わせ：' . c365_contact_email(),
    ));
    $vessel = c365_booking_vessel_name($booking);
    if ($vessel) { $body .= "\n船舶：" . $vessel; }
    if ($booking->status === 'cancelled' && (int) $booking->cancellation_fee) {
        $body .= "\nキャンセル規定に基づき、運営からご案内します。";
    }
    $batch = 'special_' . wp_generate_uuid4();
    return c365_queue_mail($booking->email, '【C365クルーズ】' . $subject,
        $body . "\n\n予約内容を確認する\n" . c365_special_manage_url($booking), $batch, $booking->id, false)
        && c365_queue_mail(c365_contact_email(), '【C365クルーズ運営】' . $subject,
            $body, 'admin_' . $batch, $booking->id, false);
}
