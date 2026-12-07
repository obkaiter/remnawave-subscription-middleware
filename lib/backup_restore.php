<?php

const BACKUP_RESTORE_UPLOAD_MAX = 256 * 1024 * 1024;
const BACKUP_RESTORE_CHUNK = 1024 * 1024;

function backup_restore_upload_path(string $id): string {
    return backup_dir() . '/upload-' . $id . '.part';
}

function backup_restore_upload(int $offset, string $body, string $upload_id): string {
    $length = strlen($body);
    if ($offset < 0 || !$length || $length > BACKUP_RESTORE_CHUNK || $offset + $length > BACKUP_RESTORE_UPLOAD_MAX) {
        throw new RuntimeException('Неверный размер загрузки. Максимальный размер ZIP — 256 МБ.');
    }
    backup_ensure_dir(backup_dir());
    if ($offset === 0) {
        foreach (glob(backup_dir() . '/upload-*.part') ?: [] as $file) {
            if ((int) @filemtime($file) < time() - 86400) @unlink($file);
        }
        if (isset($_SESSION['backup_upload'])) @unlink(backup_restore_upload_path($_SESSION['backup_upload']));
        $_SESSION['backup_upload'] = bin2hex(random_bytes(16));
    } elseif ($upload_id === '' || $upload_id !== ($_SESSION['backup_upload'] ?? '')) {
        throw new RuntimeException('Загрузка прервана. Выберите архив ещё раз.');
    }
    $id = $_SESSION['backup_upload'];
    $path = backup_restore_upload_path($id);
    clearstatcache(true, $path);
    $size = is_file($path) ? filesize($path) : 0;
    if ($size !== $offset || @file_put_contents($path, $body, FILE_APPEND) !== $length) {
        throw new RuntimeException('Не удалось сохранить ZIP. Проверьте свободное место и повторите загрузку.');
    }
    @chmod($path, 0600);
    return $id;
}

function backup_restore_queue(array $input): void {
    $id = $_SESSION['backup_upload'] ?? '';
    $size = filter_var($input['size'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => BACKUP_RESTORE_UPLOAD_MAX]]);
    if ($id === '' || $id !== ($input['upload_id'] ?? '') || $size === false || @filesize(backup_restore_upload_path($id)) !== $size) {
        throw new RuntimeException('ZIP загружен не полностью. Повторите загрузку.');
    }
    $job = ['id' => $id, 'state' => 'queued', 'password' => (string) ($input['zip_password'] ?? ''),
        'restore_options' => isset($input['restore_options'])];
    if (db_driver() === 'mysql') {
        $name = trim((string) ($input['mysql_name'] ?? ''));
        $user = trim((string) ($input['mysql_user'] ?? ''));
        if (!preg_match('/\A[A-Za-z0-9_]{1,64}\z/', $name) || $user === '' || strcasecmp($name, db_conf()['name']) === 0) {
            throw new RuntimeException('Укажите другую пустую базу MySQL/MariaDB и отдельного пользователя.');
        }
        $job['mysql'] = ['name' => $name, 'user' => $user, 'pass' => (string) ($input['mysql_password'] ?? '')];
    }
    $lock = @fopen(backup_dir() . '/restore-queue.lock', 'c');
    if (!$lock) throw new RuntimeException('Не удалось открыть очередь восстановления.');
    try {
        if (!flock($lock, LOCK_EX | LOCK_NB) || in_array(backup_read_state('restore.json')['state'] ?? '', ['queued', 'running'], true)) {
            throw new RuntimeException('Восстановление уже запущено. Дождитесь его завершения.');
        }
        // Move away from the expiring upload slot before publishing the job.
        $work = backup_dir() . '/restore-' . $id;
        backup_ensure_dir($work);
        if (!@rename(backup_restore_upload_path($id), $work . '/source.zip')) throw new RuntimeException('Не удалось подготовить ZIP к восстановлению.');
        try {
            backup_write_state('restore.json', $job);
        } catch (Throwable $e) {
            @rename($work . '/source.zip', backup_restore_upload_path($id));
            @rmdir($work);
            throw $e;
        }
        unset($_SESSION['backup_upload']);
    } finally {
        fclose($lock);
    }
}

function backup_restore_zip_entry(ZipArchive $zip, string $name, string $path, int $limit): void {
    $stat = $zip->statName($name);
    if (!$stat || $stat['size'] < 1 || $stat['size'] > $limit) throw new RuntimeException('Файл ' . $name . ' отсутствует или превышает допустимый размер.');
    $input = @$zip->getStream($name);
    if (!$input) throw new RuntimeException('Не удалось прочитать ZIP. Проверьте пароль и целостность архива.');
    $output = @fopen($path, 'xb');
    if (!$output) { fclose($input); throw new RuntimeException('Не удалось записать данные восстановления.'); }
    try {
        $total = @stream_copy_to_stream($input, $output, $stat['size'] + 1);
    } finally {
        fclose($input);
        fclose($output);
    }
    // WinZip AES AE-2 authenticates the stream and leaves the CRC field zero.
    $has_crc = $stat['crc'] !== 0 || empty($stat['encryption_method']);
    if ($total !== $stat['size'] || ($has_crc && hash_file('crc32b', $path) !== sprintf('%08x', $stat['crc']))) {
        throw new RuntimeException('Не удалось проверить данные ZIP. Проверьте пароль, целостность архива и свободное место.');
    }
    @chmod($path, 0600);
}

function backup_restore_mysql(array $target, string $work): PDO {
    $client = backup_mysql_binary(['mariadb', 'mysql']);
    if ($client === null || !function_exists('proc_open')) throw new RuntimeException('Для восстановления MySQL/MariaDB нужен клиент mariadb или mysql.');
    $pdo = pdo_connect($target, $error);
    if (!$pdo) throw new RuntimeException('Не удалось подключиться к базе восстановления. Проверьте её имя и учётные данные.');
    foreach ($pdo->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN) as $grant) {
        if (preg_match('/\AGRANT USAGE ON \*\.\* TO /i', $grant)) continue;
        if (!preg_match('/\AGRANT [A-Z _,()]+ ON `([^`]+)`\.\* TO /i', $grant, $match)
            || !in_array($match[1], [str_replace('_', '\\_', $target['name']), ctype_alnum($target['name']) ? $target['name'] : ''], true)) {
            throw new RuntimeException('Пользователь восстановления должен иметь права только на новую базу.');
        }
    }
    if ($pdo->query('SHOW FULL TABLES')->fetchColumn() !== false) throw new RuntimeException('База восстановления должна быть пустой.');
    $defaults = backup_mysql_defaults($target, $work);
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $process = @proc_open([$client, '--defaults-file=' . $defaults, '--binary-mode', '--local-infile=0',
        '--skip-reconnect', '--default-character-set=utf8mb4', '--', $target['name']],
        [0 => ['file', $work . '/database.sql', 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes);
    if (!is_resource($process) || proc_close($process) !== 0) {
        throw new RuntimeException('Импорт SQL не завершён. Проверьте права пользователя и совместимость дампа. Для повторной попытки используйте пустую базу.');
    }
    return $pdo;
}

function backup_restore_config(array $config): string {
    return "<?php\nreturn " . var_export($config, true) . ";\n";
}

function backup_restore_apply(array $job, string $work): void {
    if (!class_exists('ZipArchive')) throw new RuntimeException('На сервере требуется расширение PHP zip.');
    $driver = db_driver();
    $sqlite = $driver === 'sqlite';
    $entry = $sqlite ? 'database.sqlite3' : 'database.sql';
    $zip = new ZipArchive();
    if ($zip->open($work . '/source.zip', ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
        throw new RuntimeException('Не удалось открыть ZIP. Выберите архив, созданный прослойкой.');
    }
    try {
        if ($job['password'] !== '') $zip->setPassword($job['password']);
        if ($zip->locateName($entry) === false || $zip->locateName('config.php') === false) {
            throw new RuntimeException('Архив должен содержать бекап того же типа базы, что и текущая установка.');
        }
        backup_restore_zip_entry($zip, $entry, $work . '/' . $entry, 4 * 1024 * 1024 * 1024);
        if ($job['restore_options']) {
            backup_restore_zip_entry($zip, 'backup-options.json', $work . '/options.json', 65536);
            $options = json_decode(file_get_contents($work . '/options.json'), true);
            $defaults = backup_default_settings();
            if (!is_array($options)) throw new RuntimeException('Настройки бекапов в архиве повреждены.');
            foreach (array_intersect_key($options, $defaults) as $key => $value) {
                if ($key === 'topic_id' && ($value === null || (is_int($value) && $value > 0))) continue;
                if (gettype($value) !== gettype($defaults[$key])) throw new RuntimeException('Настройки бекапов в архиве имеют неверный формат.');
            }
            if (($options['interval_hours'] ?? 24) < 1 || ($options['interval_hours'] ?? 24) > 744
                || ($options['keep'] ?? 7) < 1 || ($options['keep'] ?? 7) > 90) {
                throw new RuntimeException('В архиве указано неверное расписание или число копий.');
            }
        }
        foreach (['png', 'jpg', 'gif', 'webp', 'svg', 'ico'] as $ext) {
            $logo = 'brand_logo.' . $ext;
            if ($zip->locateName('admin/assets/' . $logo) !== false) {
                backup_restore_zip_entry($zip, 'admin/assets/' . $logo, $work . '/' . $logo, 1024 * 1024);
            }
        }
    } finally {
        $zip->close();
    }

    $config = cfg();
    if ($sqlite) {
        $destination = ['driver' => 'sqlite', 'path' => $work . '/' . $entry];
        $pdo = new PDO('sqlite:' . $destination['path'], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('PRAGMA trusted_schema=OFF');
        if ($pdo->query('PRAGMA quick_check')->fetchColumn() !== 'ok') throw new RuntimeException('Проверка целостности SQLite не пройдена.');
    } else {
        if (empty($job['mysql']) || strcasecmp($job['mysql']['name'], $config['db']['name']) === 0) {
            throw new RuntimeException('Для SQL-дампа нужна отдельная пустая база.');
        }
        $destination = array_replace($config['db'], $job['mysql']);
        $pdo = backup_restore_mysql($destination, $work);
    }
    if (!db_table_exists($pdo, $driver, 'settings')) throw new RuntimeException('В базе отсутствует таблица настроек прослойки.');
    $pdo->query('SELECT k, v FROM settings LIMIT 1')->closeCursor();
    $brand = json_decode((string) $pdo->query("SELECT v FROM settings WHERE k = 'brand_cache'")->fetchColumn(), true);
    $logo = is_array($brand) ? ($brand['logo_file'] ?? '') : '';
    if (is_string($logo) && preg_match('~\A(?:assets/brand_logo|index\.php\?restored_logo=[a-f0-9]{32})\.(png|jpg|gif|webp|svg|ico)\z~', $logo, $match)
        && is_file($work . '/brand_logo.' . $match[1])) {
        $brand['logo_file'] = 'index.php?restored_logo=' . $job['id'] . '.' . $match[1];
        $pdo->prepare("UPDATE settings SET v = ? WHERE k = 'brand_cache'")->execute([json_encode($brand, JSON_THROW_ON_ERROR)]);
    }
    $pdo = null;

    // Keep installation credentials and switch databases only after validation.
    $previous = $work . '/previous-config.php';
    $old_config = backup_restore_config($config);
    if (@file_put_contents($previous, $old_config) !== strlen($old_config) || !@chmod($previous, 0600)) {
        throw new RuntimeException('Не удалось сохранить конфигурацию для отката.');
    }
    $config['db'] = $destination;
    $config['backup_restore_id'] = $job['id'];
    if ($job['restore_options']) $config['backup_restore_options'] = $job['id'];
    $path = config_path();
    $temp = dirname($path) . '/.restore-' . bin2hex(random_bytes(16)) . '.php';
    try {
        $php = backup_restore_config($config);
        if (@file_put_contents($temp, $php) !== strlen($php) || !@chmod($temp, 0640) || !@rename($temp, $path)) {
            throw new RuntimeException('Не удалось переключиться на восстановленную базу.');
        }
    } finally {
        if (is_file($temp)) @unlink($temp);
    }
}

function backup_restore_run(): bool {
    $job = backup_read_state('restore.json');
    if (!in_array($job['state'] ?? '', ['queued', 'running'], true)) return false;
    $lock = @fopen(backup_dir() . '/worker.lock', 'c');
    if (!$lock) throw new RuntimeException('Не удалось открыть очередь восстановления.');
    try {
        if (!flock($lock, LOCK_EX | LOCK_NB)) return true;
        $job = backup_read_state('restore.json');
        if (!in_array($job['state'] ?? '', ['queued', 'running'], true)) return false;
        $id = $job['id'] ?? '';
        if (!preg_match('/\A[a-f0-9]{32}\z/', $id)) throw new RuntimeException('Неверный идентификатор восстановления.');
        $work = backup_dir() . '/restore-' . $id;
        $success = false;
        $message = '';
        try {
            if ($job['state'] === 'running') {
                if ((cfg()['backup_restore_id'] ?? '') !== $id) throw new RuntimeException('Предыдущая попытка восстановления была прервана.');
            } else {
                $job['state'] = 'running';
                backup_write_state('restore.json', $job);
                backup_restore_apply($job, $work);
            }
            $success = true;
            $message = 'База восстановлена. Прежняя база и конфигурация сохранены для отката.';
        } catch (PDOException $e) {
            $message = 'Не удалось проверить восстановленную базу. Рабочая база не переключена.';
        } catch (RuntimeException $e) {
            $message = $e->getMessage();
        } catch (Throwable $e) {
            $message = 'Восстановление не завершено. Проверьте журнал фоновой задачи.';
            error_log('submw backup restore: ' . get_class($e));
        }
        foreach (['source.zip', 'database.sql', 'database.cnf'] as $file) if (is_file($work . '/' . $file)) @unlink($work . '/' . $file);
        if (!$success) backup_clean_work($work);
        backup_write_state('restore.json', ['state' => $success ? 'done' : 'failed', 'message' => $message, 'id' => $id]);
        return true;
    } finally {
        fclose($lock);
    }
}
