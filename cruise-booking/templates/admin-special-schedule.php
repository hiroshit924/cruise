<?php
if (!defined('ABSPATH')) { exit; }

$render_boat = static function ($selected_vessel, $capacity, $priority = C365_SPECIAL_MAX_PRIORITY) use ($vessels) {
    ?>
    <div class="c365-schedule-fields c365-schedule-boat" data-c365-boat>
        <label>船舶
            <select data-c365-vessel required>
                <option value="">船を選択</option>
                <?php if ($selected_vessel === 0) : ?>
                    <option value="0" selected>船舶未指定（既存枠）</option>
                <?php elseif ($selected_vessel && !isset($vessels[$selected_vessel])) : ?>
                    <option value="<?php echo esc_attr($selected_vessel); ?>" selected><?php
                        echo esc_html((get_the_title($selected_vessel) ?: '船舶 #' . $selected_vessel) . '（公開対象外）');
                    ?></option>
                <?php endif; ?>
                <?php foreach ($vessels as $id => $title) : ?>
                    <option value="<?php echo esc_attr($id); ?>" <?php selected($id, $selected_vessel); ?>><?php echo esc_html($title); ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>定員（名）
            <input type="number" min="1" max="999" step="1" data-c365-capacity required value="<?php echo esc_attr($capacity); ?>">
        </label>
        <label>優先度
            <input type="number" min="0" max="<?php echo esc_attr(C365_SPECIAL_MAX_PRIORITY); ?>" step="1" data-c365-priority required value="<?php echo esc_attr($priority); ?>" aria-describedby="c365-priority-help">
        </label>
        <button type="button" class="button" data-c365-remove-boat>この船を外す</button>
    </div>
    <?php
};

$render_departure = static function ($departure) use ($render_boat, $vessels) {
    $invite_code = $departure['invite_code'] ?? '';
    ?>
    <fieldset class="c365-schedule-departure" data-c365-departure>
        <legend><span data-c365-legend>出航枠</span>
            <span class="c365-invite-mark" data-c365-invite-mark <?php echo $invite_code === '' ? 'hidden' : ''; ?>>特別ご招待枠</span>
        </legend>
        <div class="c365-schedule-fields c365-schedule-times">
            <label>開催日
                <input type="date" min="2000-01-01" max="9999-12-31" data-c365-date required value="<?php echo esc_attr($departure['date']); ?>">
            </label>
            <label>出航時刻
                <input type="time" data-c365-time required value="<?php echo esc_attr($departure['time']); ?>">
            </label>
            <label>所要時間（分）
                <input type="number" min="1" max="1440" step="1" data-c365-duration required value="<?php echo esc_attr($departure['minutes']); ?>">
            </label>
        </div>
        <div data-c365-boats>
            <?php foreach ($departure['vessels'] as $id => $capacity) { $render_boat($id, $capacity, $departure['priorities'][$id] ?? C365_SPECIAL_MAX_PRIORITY); } ?>
        </div>
        <label class="c365-schedule-invite"><input type="checkbox" data-c365-invite-only <?php checked($invite_code !== ''); ?>> 特別ご招待枠</label>
        <div class="c365-schedule-invite-code" data-c365-invite-details <?php echo $invite_code === '' ? 'hidden' : ''; ?>>
            <?php if ($invite_code !== '') : ?>
                <label>現在の特別予約コード
                    <input type="text" value="<?php echo esc_attr($invite_code); ?>" readonly autocomplete="off">
                </label>
                <label><input type="checkbox" data-c365-rotate-code> 保存時にコードを再発行する</label>
            <?php endif; ?>
            <label>特別予約コードを指定（任意）
                <input type="text" data-c365-custom-code pattern="[A-Za-z0-9]{6}" maxlength="6" placeholder="A7K2M9"
                    autocomplete="off" autocapitalize="characters" spellcheck="false" <?php disabled($invite_code === ''); ?>>
            </label>
            <p class="description">半角英数字6文字で入力してください。大文字と小文字は区別しません。<?php echo $invite_code === '' ? '空欄で保存すると自動発行します。' : '空欄で保存すると、現在のコードを使います。'; ?></p>
        </div>
        <div class="c365-schedule-actions">
            <button type="button" class="button" data-c365-add-boat <?php disabled(!$vessels); ?>>船を追加</button>
            <button type="button" class="button c365-remove-departure" data-c365-remove-departure>この出航枠を削除</button>
        </div>
    </fieldset>
    <?php
};
?>
<section id="c365-special-schedule" aria-labelledby="c365-special-schedule-title" data-has-vessels="<?php echo $vessels ? '1' : '0'; ?>">
    <h3 id="c365-special-schedule-title">出航スケジュール（日本時間）</h3>
    <p>同じ時刻に出航する船は、1つの出航枠に追加してください。保存した開催日は通常の出航枠の新規予約受付を終日停止します。</p>
    <p id="c365-priority-help">1組全員が乗れる船のうち、優先度の数値が小さい船から割り当てます。同じ優先度の船は空席が少ない方から埋めます。</p>
    <p>特別ご招待枠を予約するには、共有URLと出航枠ごとの特別予約コードが必要です。</p>
    <?php if (!$vessels) : ?>
        <p><a href="<?php echo esc_url(admin_url('post-new.php?post_type=c365_vessel')); ?>">使用船舶を登録</a>すると、出航枠に船を追加できます。</p>
    <?php endif; ?>
    <div data-c365-departures>
        <?php foreach ($departures as $departure) { $render_departure($departure); } ?>
    </div>
    <button type="button" class="button" data-c365-add-departure <?php disabled(!$vessels); ?>>出航枠を追加</button>
    <p class="description">予約履歴のある枠は削除や所要時間の変更ができません。その枠で予約履歴のある船は取り外しや定員の削減ができません。</p>
    <input type="hidden" name="schedule_form" value="">
    <noscript><p>出航スケジュールを編集して保存するには、JavaScript を有効にしてください。</p></noscript>

    <template data-c365-new-departure>
        <?php $render_departure(array('date' => '', 'time' => '', 'minutes' => '', 'vessels' => array('' => ''))); ?>
    </template>
    <template data-c365-new-boat>
        <?php $render_boat('', ''); ?>
    </template>
</section>
