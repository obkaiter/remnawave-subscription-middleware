<?php
$backup = backup_settings();
$backup_status = backup_read_state('status.json');
$backup_request = backup_read_state('request.json');
$backup_files = backup_archives();
$backup_now = time();
$backup_next = backup_next_run($backup, $backup_status, $backup_now);
?>
<div class="card">
    <h2>Расписание</h2>
    <p class="muted">ZIP-архив содержит базу прослойки, конфигурацию установки и сохранённый логотип.</p>
    <form method="post">
        <input type="hidden" name="csrf" value="<?= h($token) ?>">
        <input type="hidden" name="action" value="backup_save">
        <div class="set-row">
            <div class="set-info"><label class="set-t" for="backup-enabled">Автоматические бекапы</label></div>
            <label class="switch"><input id="backup-enabled" type="checkbox" name="enabled" <?= $backup['enabled'] ? 'checked' : '' ?>><span class="sl"></span></label>
        </div>
        <div class="set-row">
            <div class="set-info"><label class="set-t" for="backup-hours">Интервал в часах</label></div>
            <input id="backup-hours" type="number" name="interval_hours" min="1" max="744" value="<?= (int) $backup['interval_hours'] ?>" required>
        </div>
        <div class="set-row">
            <div class="set-info"><label class="set-t" for="backup-keep">Количество копий на сервере</label><div class="set-d">Старые копии удаляются после создания новой.</div></div>
            <input id="backup-keep" type="number" name="keep" min="1" max="90" value="<?= (int) $backup['keep'] ?>" required>
        </div>

        <h2 style="margin-top:1.4rem">Telegram</h2>
        <div class="set-row">
            <div class="set-info"><label class="set-t" for="backup-telegram">Отправлять ZIP-бекапы в Telegram</label><div class="set-d">Бот отправляет архивы до 50 МБ отдельным файлом.</div></div>
            <label class="switch"><input id="backup-telegram" type="checkbox" name="telegram" <?= $backup['telegram'] ? 'checked' : '' ?>><span class="sl"></span></label>
        </div>
        <div class="set-row">
            <div class="set-info"><label class="set-t" for="backup-reports">Отправлять отчёты</label><div class="set-d">При успехе — подпись к файлу. При ошибке — отдельное сообщение.</div></div>
            <label class="switch"><input id="backup-reports" type="checkbox" name="reports" <?= $backup['reports'] ? 'checked' : '' ?>><span class="sl"></span></label>
        </div>
        <div class="row">
            <div>
                <label for="backup-token">Токен бота</label>
                <input id="backup-token" type="password" name="bot_token" autocomplete="new-password" maxlength="121" placeholder="<?= $backup['bot_token'] !== '' ? 'Токен сохранён' : 'Токен от BotFather' ?>">
                <?php if ($backup['bot_token'] !== ''): ?><label><input type="checkbox" name="clear_bot_token"> Удалить сохранённый токен</label><?php endif; ?>
            </div>
            <div>
                <label for="backup-chat">Chat ID</label>
                <input id="backup-chat" type="text" name="chat_id" maxlength="33" value="<?= h($backup['chat_id']) ?>" placeholder="123456789, -100… или @канал">
                <div class="set-d">Для личного чата сначала нажмите «Старт» у бота. Для группы или канала дайте боту право отправлять файлы.</div>
            </div>
            <div>
                <label for="backup-topic">Topic ID</label>
                <input id="backup-topic" type="text" name="topic_id" inputmode="numeric" pattern="[1-9][0-9]*" value="<?= h($backup['topic_id'] ?? '') ?>" placeholder="Необязательно">
                <div class="set-d">ID темы в указанном чате. Оставьте пустым для отправки по Chat ID.</div>
            </div>
        </div>
        <div class="row">
            <div>
                <label for="backup-password">Пароль новых ZIP-архивов</label>
                <input id="backup-password" type="password" name="password" autocomplete="new-password" maxlength="256" placeholder="<?= $backup['password'] !== '' ? 'Пароль сохранён' : 'Необязательно' ?>">
                <?php if ($backup['password'] !== ''): ?><label><input type="checkbox" name="clear_password"> Удалить сохранённый пароль</label><?php endif; ?>
                <div class="set-d">В архиве есть ключи и токены. Используйте приватный чат и храните пароль от архива отдельно.</div>
            </div>
        </div>
        <button type="submit">Сохранить настройки</button>
    </form>
</div>

<div class="card">
    <h2>Архивы</h2>
    <form method="post">
        <input type="hidden" name="csrf" value="<?= h($token) ?>">
        <input type="hidden" name="action" value="backup_run">
        <button type="submit" class="ghost">Создать бекап сейчас</button>
    </form>
    <?php if (!empty($backup_status['running'])): ?>
        <p class="muted">Создаётся бекап. Запуск <?= h(date('d.m.Y H:i', $backup_status['started_at'])) ?>.</p>
    <?php elseif (($backup_request['id'] ?? '') !== ($backup_status['handled_request'] ?? '')): ?>
        <p class="muted">Бекап в очереди.</p>
        <?php if ($backup_now - ($backup_request['queued_at'] ?? $backup_now) > 120): ?>
            <p class="warn">Очередь ждёт больше двух минут. Проверьте, запущена ли фоновая задача бекапов.</p>
        <?php endif; ?>
    <?php endif; ?>
    <?php if (!empty($backup_status['finished_at'])): ?>
        <p class="muted">Последний запуск <?= h(date('d.m.Y H:i', $backup_status['finished_at'])) ?>. <?= empty($backup_status['error']) ? 'Архив создан.' : h($backup_status['error']) ?> <?= h($backup_status['telegram'] ?? '') ?> <?= h($backup_status['warning'] ?? '') ?></p>
    <?php endif; ?>
    <p class="muted"><?php if ($backup_next === null): ?>Автоматические бекапы выключены.<?php elseif ($backup_next <= $backup_now): ?>Запуск при ближайшей проверке расписания.<?php else: ?>Следующий запуск <?= h(date('d.m.Y H:i', $backup_next)) ?>.<?php endif; ?></p>
    <?php if (!$backup_files): ?>
        <p class="muted">Архивов пока нет.</p>
    <?php else: ?>
        <div style="overflow-x:auto">
            <table class="logtbl">
                <thead><tr><th>Файл</th><th>Создан</th><th>Размер</th></tr></thead>
                <tbody>
                <?php foreach ($backup_files as $name => $file): ?>
                    <tr>
                        <td><a href="?backup_download=<?= h(rawurlencode($name)) ?>&amp;csrf=<?= h($token) ?>" download><?= h($name) ?></a></td>
                        <td><?= h(date('d.m.Y H:i', $file['ts'])) ?></td>
                        <td><?= h(metrics_fmt_bytes($file['bytes'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
