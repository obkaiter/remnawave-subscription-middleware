<?php

const BACKUP_TELEGRAM_MAX_BYTES = 50_000_000;

function backup_dir(): string {
    return dirname(__DIR__) . '/data/backups';
}

function backup_ensure_dir(string $dir): void {
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException('Не удалось создать каталог бекапов. Проверьте права на data/.');
    }
}

function backup_default_settings(): array {
    return [
        'enabled' => false,
        'interval_hours' => 24,
        'keep' => 7,
        'telegram' => false,
        'reports' => true,
        'bot_token' => '',
        'chat_id' => '',
        'topic_id' => null,
        'password' => '',
    ];
}

function backup_options_file(): string {
    $id = cfg()['backup_restore_options'] ?? '';
    return is_string($id) && preg_match('/\A[a-f0-9]{32}\z/', $id) ? 'restore-' . $id . '/options.json' : 'options.json';
}

function backup_settings(): array {
    return array_replace(backup_default_settings(), backup_read_state(backup_options_file()));
}

function backup_save_settings(array $input): void {
    $options = backup_settings();
    foreach (['interval_hours' => [1, 744], 'keep' => [1, 90]] as $key => [$min, $max]) {
        $value = filter_var($input[$key] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
        if ($value === false) throw new RuntimeException('Укажите интервал от 1 до 744 часов и количество копий от 1 до 90.');
        $options[$key] = $value;
    }
    foreach (['enabled', 'telegram', 'reports'] as $key) $options[$key] = isset($input[$key]);

    $token = trim(is_string($input['bot_token'] ?? null) ? $input['bot_token'] : '');
    if ($token !== '' && !preg_match('/\A\d{1,20}:[A-Za-z0-9_-]{20,100}\z/', $token)) {
        throw new RuntimeException('Укажите токен бота в формате BotFather.');
    }
    if ($token !== '') $options['bot_token'] = $token;
    if (isset($input['clear_bot_token'])) $options['bot_token'] = '';
    $options['chat_id'] = trim(is_string($input['chat_id'] ?? null) ? $input['chat_id'] : '');
    if ($options['chat_id'] !== '' && !preg_match('/\A(?:-?[1-9]\d{0,19}|@[A-Za-z0-9_]{5,32})\z/', $options['chat_id'])) {
        throw new RuntimeException('Укажите числовой ID чата или @username канала.');
    }
    $topic = $input['topic_id'] ?? '';
    if (is_string($topic)) $topic = trim($topic);
    $topic_id = $topic === '' ? null : filter_var($topic, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($topic_id === false) throw new RuntimeException('Укажите положительное целое число в поле Topic ID.');
    $options['topic_id'] = $topic_id;

    if ($options['telegram'] && ($options['bot_token'] === '' || $options['chat_id'] === '')) {
        throw new RuntimeException('Для отправки файлов в Telegram укажите токен бота и чат.');
    }
    $password = is_string($input['password'] ?? null) ? $input['password'] : '';
    if (strlen($password) > 256 || str_contains($password, "\0")) throw new RuntimeException('Пароль ZIP должен занимать не более 256 байт.');
    if ($password !== '') $options['password'] = $password;
    if (isset($input['clear_password'])) $options['password'] = '';

    backup_write_state(backup_options_file(), $options);
}

function backup_write_state(string $file, array $value): void {
    $path = backup_dir() . '/' . $file;
    $dir = dirname($path);
    backup_ensure_dir($dir);
    $temp = @tempnam($dir, '.state-');
    if ($temp === false) throw new RuntimeException('Не удалось подготовить файл состояния бекапов.');
    try {
        $json = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if (@file_put_contents($temp, $json) !== strlen($json) || !@rename($temp, $path)) {
            throw new RuntimeException('Не удалось записать состояние бекапов.');
        }
    } finally {
        if (is_file($temp)) @unlink($temp);
    }
}

function backup_read_state(string $file): array {
    $value = json_decode((string) @file_get_contents(backup_dir() . '/' . $file), true);
    return is_array($value) ? $value : [];
}

function backup_request(): void {
    backup_write_state('request.json', ['id' => bin2hex(random_bytes(8)), 'queued_at' => time()]);
}

function backup_next_run(array $options, array $status, int $now): ?int {
    if (!$options['enabled']) return null;
    $last = (int) ($status['finished_at'] ?? 0);
    return $last ? $last + $options['interval_hours'] * 3600 : $now;
}

function backup_archive_path(string $name): ?string {
    if (!preg_match('/\Asubmw-\d{8}T\d{6}Z-[a-f0-9]{8}\.zip\z/', $name)) return null;
    $path = backup_dir() . '/' . $name;
    return !is_link($path) && is_file($path) ? $path : null;
}

function backup_archives(): array {
    $archives = [];
    foreach (glob(backup_dir() . '/submw-*.zip') ?: [] as $file) {
        $name = basename($file);
        if (backup_archive_path($name) === null) continue;
        $size = @filesize($file);
        $ts = @filemtime($file);
        if ($size !== false && $ts !== false) $archives[$name] = ['bytes' => $size, 'ts' => $ts];
    }
    krsort($archives, SORT_STRING);
    return $archives;
}

function backup_mysql_binary(array $clients): ?string {
    $suffix = PHP_OS_FAMILY === 'Windows' ? '.exe' : '';
    foreach ($clients as $client) {
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $path) {
            if ($path === '') continue;
            $candidate = $path . DIRECTORY_SEPARATOR . $client . $suffix;
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }
    }
    return null;
}

function backup_mysql_defaults(array $config, string $work): string {
    $defaults = $work . '/database.cnf';
    $settings = ['host' => $config['host'], 'port' => $config['port'] ?? 3306, 'user' => $config['user'], 'password' => $config['pass']];
    $contents = "[client]\n";
    foreach ($settings as $key => $value) $contents .= $key . '="' . addcslashes((string) $value, "\\\"\n\r\t") . "\"\n";
    if (@file_put_contents($defaults, $contents) !== strlen($contents)) throw new RuntimeException('Не удалось записать параметры подключения к базе.');
    @chmod($defaults, 0600);
    return $defaults;
}

function backup_mysql_dump(array $config, string $work): void {
    $binary = backup_mysql_binary(['mariadb-dump', 'mysqldump']);
    if ($binary === null || !function_exists('proc_open')) {
        throw new RuntimeException('Для бекапа MySQL/MariaDB нужен mariadb-dump или mysqldump и доступ к proc_open.');
    }
    $defaults = backup_mysql_defaults($config, $work);

    $command = [$binary, '--defaults-file=' . $defaults, '--single-transaction', '--quick', '--hex-blob',
        '--no-tablespaces', '--skip-add-locks', '--default-character-set=utf8mb4'];
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    // Oracle MySQL otherwise records server-wide GTID data alongside the application schema.
    if (str_starts_with(basename($binary), 'mysqldump')) {
        $version_check = @proc_open([$binary, '--no-defaults', '--version'], [1 => ['pipe', 'w'], 2 => ['file', $null, 'w']], $pipes);
        if (!is_resource($version_check)) throw new RuntimeException('Не удалось определить версию mysqldump.');
        $version = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        if (proc_close($version_check) !== 0) throw new RuntimeException('Не удалось определить версию mysqldump.');
        if (stripos($version, 'MariaDB') === false) {
            $command[] = '--set-gtid-purged=OFF';
            if (preg_match('/\b(?:Distrib|Ver)\s+(?:[89]|[1-9]\d+)\./i', $version)) $command[] = '--column-statistics=0';
        }
    }
    $command[] = '--';
    $command[] = (string) $config['name'];
    $process = @proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $work . '/database.sql', 'w'], 2 => ['file', $null, 'w']], $pipes, $work, null, ['bypass_shell' => true]);
    if (!is_resource($process)) throw new RuntimeException('Не удалось запустить экспорт MySQL/MariaDB.');
    fclose($pipes[0]);
    $code = proc_close($process);
    if ($code !== 0 || !filesize($work . '/database.sql')) {
        throw new RuntimeException('Экспорт MySQL/MariaDB завершился с кодом ' . $code . '. Проверьте соединение с БД и права пользователя.');
    }
}

function backup_create_archive(array $options, string $work, int $now): string {
    if (!class_exists('ZipArchive')) throw new RuntimeException('Для создания бекапов установите расширение PHP zip.');
    $config = cfg();
    unset($config['backup_restore_id'], $config['backup_restore_options']);
    $driver = db_driver();
    if ($driver === 'sqlite' && !is_file(($config['db']['path'] ?? '') ?: default_db_path())) {
        throw new RuntimeException('Файл SQLite не найден. Проверьте путь к базе.');
    }
    $pdo = db();
    if (!$pdo || !db_table_exists($pdo, $driver, 'settings')) throw new RuntimeException('Не удалось открыть базу прослойки. Проверьте подключение и настройки БД.');
    if ($driver === 'mysql') {
        $database = 'database.sql';
        backup_mysql_dump($config['db'], $work);
    } else {
        $database = 'database.sqlite3';
        // VACUUM INTO reads a consistent snapshot, including committed data still in WAL.
        $pdo->prepare('VACUUM INTO ?')->execute([$work . '/' . $database]);
    }

    $name = 'submw-' . gmdate('Ymd\THis\Z', $now) . '-' . bin2hex(random_bytes(4)) . '.zip';
    $temp = $work . '/archive.zip';
    $zip = new ZipArchive();
    if ($zip->open($temp, ZipArchive::CREATE | ZipArchive::EXCL) !== true) throw new RuntimeException('Не удалось создать ZIP-архив.');
    try {
        $ok = $zip->addFile($work . '/' . $database, $database)
            && $zip->addFromString('config.php', "<?php\n\nreturn " . var_export($config, true) . ";\n")
            && $zip->addFromString('backup-options.json', json_encode($options, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $restored_logo = brand_restored_logo(service_brand()['logo_file']);
        $logos = $restored_logo !== null ? [$restored_logo] : (glob(brand_dir() . '/brand_logo.*') ?: []);
        foreach ($logos as $logo) {
            $contents = @file_get_contents($logo);
            if ($contents !== false) $ok = $zip->addFromString('admin/assets/' . basename($logo), $contents) && $ok;
        }
        if ($ok && $options['password'] !== '') {
            for ($i = 0; $i < $zip->numFiles && $ok; $i++) {
                $ok = @$zip->setEncryptionIndex($i, ZipArchive::EM_AES_256, $options['password']);
            }
            if (!$ok) throw new RuntimeException('Не удалось зашифровать ZIP. Проверьте поддержку AES-256 в PHP zip.');
        }
    } finally {
        $closed = @$zip->close();
    }
    if (!$ok || !$closed || !@chmod($temp, 0600) || !@rename($temp, backup_dir() . '/' . $name)) {
        throw new RuntimeException('Не удалось сохранить ZIP-архив. Проверьте свободное место и права на каталог.');
    }
    return $name;
}

function backup_telegram_send(array $options, string $method, array $fields, int $timeout): void {
    $destination = ['chat_id' => $options['chat_id']];
    if ($options['topic_id'] !== null) $destination['message_thread_id'] = $options['topic_id'];
    $curl = curl_init('https://api.telegram.org/bot' . $options['bot_token'] . '/' . $method);
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $destination + $fields,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => $timeout,
    ]);
    $response = curl_exec($curl);
    $error = curl_errno($curl);
    $code = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);
    if ($error) throw new RuntimeException('Ошибка соединения с Telegram (cURL ' . $error . ').');
    $data = json_decode((string) $response, true);
    if ($code !== 200 || empty($data['ok'])) {
        $messages = [400 => 'Проверьте Chat ID, Topic ID (если указан) и доступ бота к чату.', 401 => 'Проверьте токен бота.', 403 => 'Разрешите боту отправлять сообщения в этот чат.'];
        throw new RuntimeException('Telegram вернул HTTP ' . $code . '. ' . ($messages[$code] ?? 'Попробуйте запустить бекап ещё раз.'));
    }
}

function backup_run(): void {
    if (!is_installed()) return;
    $options = backup_settings();
    $status = backup_read_state('status.json');
    $request = backup_read_state('request.json')['id'] ?? '';
    $dir = backup_dir();
    $work = $dir . '/.work';
    $next = backup_next_run($options, $status, time());
    if ($request === ($status['handled_request'] ?? '') && ($next === null || $next > time()) && empty($status['running']) && !is_dir($work)) return;

    backup_ensure_dir($dir);
    $lock = @fopen($dir . '/worker.lock', 'c');
    if (!$lock) throw new RuntimeException('Не удалось открыть файл блокировки бекапов.');
    if (!flock($lock, LOCK_EX | LOCK_NB)) { fclose($lock); return; }

    try {
        // A worker can finish, or the administrator can change settings, before we get the lock.
        $options = backup_settings();
        $status = backup_read_state('status.json');
        $request = backup_read_state('request.json')['id'] ?? '';
        $now = time();
        $next = backup_next_run($options, $status, $now);
        $needs_run = $request !== ($status['handled_request'] ?? '') || ($next !== null && $next <= $now);
        if (!$needs_run) {
            if (!empty($status['running'])) {
                $status['running'] = false;
                $status['finished_at'] = $now;
                $status['error'] = 'Предыдущий запуск бекапа прерван.';
                $status['telegram'] = '';
                $status['warning'] = '';
                backup_write_state('status.json', $status);
            }
            return;
        }

        backup_clean_work($work);
        $status['started_at'] = $now;
        $status['running'] = true;
        backup_write_state('status.json', $status);
        $result = ['archive' => '', 'error' => '', 'telegram' => '', 'warning' => ''];
        try {
            backup_ensure_dir($work);
            $result['archive'] = backup_create_archive($options, $work, $now);
            $archives = backup_archives();
            unset($archives[$result['archive']]);
            foreach (array_slice(array_keys($archives), $options['keep'] - 1) as $old) {
                $path = backup_archive_path($old);
                if ($path !== null && !@unlink($path)) $result['warning'] = 'Не удалось удалить часть старых архивов.';
            }
        } catch (PDOException $e) {
            $result['error'] = 'Не удалось сделать снимок SQLite (код ' . $e->getCode() . '). Проверьте доступ к БД и свободное место.';
        } catch (RuntimeException $e) {
            $result['error'] = $e->getMessage();
        } catch (Throwable $e) {
            $result['error'] = 'Не удалось создать архив. Проверьте журнал фоновой задачи.';
            error_log('submw backup archive: ' . get_class($e));
        }
        backup_clean_work($work);

        if ($options['telegram']) {
            $result['telegram'] = backup_deliver($options, $result['archive'], $result['error']);
        }
        $result += ['started_at' => $now, 'finished_at' => time(), 'running' => false, 'handled_request' => $request];
        backup_write_state('status.json', $result);
    } finally {
        backup_clean_work($work);
        fclose($lock);
    }
}

function backup_clean_work(string $work): void {
    if (!is_dir($work)) return;
    foreach (glob($work . '/*') ?: [] as $file) if (is_file($file)) @unlink($file);
    @rmdir($work);
}

function backup_deliver(array $options, string $archive, string $error): string {
    if (!extension_loaded('curl')) return 'Для отправки в Telegram установите расширение PHP curl.';
    if ($archive !== '') {
        try {
            $file = backup_archive_path($archive);
            if ($file === null) throw new RuntimeException('Архив для отправки не найден.');
            $bytes = filesize($file);
            if ($bytes > BACKUP_TELEGRAM_MAX_BYTES) throw new RuntimeException('Архив превышает лимит Telegram в 50 МБ. Скачайте его в разделе «Бекапы».');
            $fields = ['document' => new CURLFile($file, 'application/zip', $archive)];
            if ($options['reports']) $fields['caption'] = 'Бекап Subscription Middleware создан. Размер: ' . metrics_fmt_bytes($bytes) . '.';
            backup_telegram_send($options, 'sendDocument', $fields, 180);
            return 'Архив доставлен в Telegram.';
        } catch (RuntimeException $e) {
            $error = $e->getMessage();
        }
    }
    if ($options['reports']) {
        $detail = $archive !== '' ? $error . ' ' : '';
        try {
            backup_telegram_send($options, 'sendMessage', ['text' => 'Бекапы Subscription Middleware. ' . $error], 15);
            return $detail . 'Отчёт об ошибке отправлен в Telegram.';
        } catch (RuntimeException $e) {
            return $detail . 'Отчёт в Telegram не доставлен. ' . $e->getMessage();
        }
    }
    return $archive !== '' ? $error : '';
}
