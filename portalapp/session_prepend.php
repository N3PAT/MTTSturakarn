<?php
/**
 * session_prepend.php — เก็บ Session ลงฐานข้อมูล (ตาราง php_sessions)
 *
 * ทำงานอัตโนมัติก่อนทุกหน้า PHP ผ่าน auto_prepend_file (ตั้งใน Dockerfile)
 * จึงไม่ต้องแก้ session_start() ในไฟล์อื่นเลย
 *
 * เหตุผล: บน Render ไฟล์ในเครื่องจะถูกล้างทุกครั้งที่ deploy ใหม่ (commit ลง GitHub)
 * Session แบบไฟล์เลยหาย -> ทุกคนโดนเด้งไปหน้า login
 * เก็บใน DB แทน -> deploy กี่ครั้งก็ยัง login ค้างอยู่
 */
if (PHP_SAPI === 'cli') {
    return;
}

// ไม่แสดง error/warning บนหน้าเว็บ (ดูได้ใน Logs ของ Render)
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');

if (!class_exists('MttsDbSessionHandler')) {
    class MttsDbSessionHandler implements SessionHandlerInterface
    {
        private mysqli $db;

        public function __construct(mysqli $db)
        {
            $this->db = $db;
        }

        public function open(string $savePath, string $sessionName): bool
        {
            return true;
        }

        public function close(): bool
        {
            return true;
        }

        public function read(string $id): string|false
        {
            try {
                $stmt = $this->db->prepare('SELECT data FROM php_sessions WHERE id = ? LIMIT 1');
                $stmt->bind_param('s', $id);
                $stmt->execute();
                $res = $stmt->get_result();
                $row = $res ? $res->fetch_assoc() : null;
                $stmt->close();
                return $row ? (string)$row['data'] : '';
            } catch (Throwable $e) {
                error_log('session read: ' . $e->getMessage());
                return '';
            }
        }

        public function write(string $id, string $data): bool
        {
            try {
                $now  = time();
                $stmt = $this->db->prepare(
                    'INSERT INTO php_sessions (id, data, last_access) VALUES (?, ?, ?)
                     ON DUPLICATE KEY UPDATE data = VALUES(data), last_access = VALUES(last_access)'
                );
                $stmt->bind_param('ssi', $id, $data, $now);
                $ok = $stmt->execute();
                $stmt->close();
                return (bool)$ok;
            } catch (Throwable $e) {
                error_log('session write: ' . $e->getMessage());
                return false;
            }
        }

        public function destroy(string $id): bool
        {
            try {
                $stmt = $this->db->prepare('DELETE FROM php_sessions WHERE id = ?');
                $stmt->bind_param('s', $id);
                $ok = $stmt->execute();
                $stmt->close();
                return (bool)$ok;
            } catch (Throwable $e) {
                error_log('session destroy: ' . $e->getMessage());
                return false;
            }
        }

        public function gc(int $max_lifetime): int|false
        {
            try {
                $oldest = time() - $max_lifetime;
                $stmt   = $this->db->prepare('DELETE FROM php_sessions WHERE last_access < ?');
                $stmt->bind_param('i', $oldest);
                $stmt->execute();
                $n = $stmt->affected_rows;
                $stmt->close();
                return $n >= 0 ? $n : 0;
            } catch (Throwable $e) {
                return 0;
            }
        }
    }
}

(function () {
    $lifetime = 2592000; // 30 วัน (ตรงกับ login.php)

    $host = getenv('Host') ?: '';
    $port = (int)getenv('Port');
    $user = getenv('User') ?: '';
    $pass = getenv('Password') ?: '';
    $name = getenv('Databasename') ?: '';
    if ($host === '' || $user === '' || $name === '') {
        return; // ไม่มีค่าเชื่อมต่อ -> ใช้ session แบบไฟล์ตามปกติ
    }

    try {
        $db = mysqli_init();
        $db->options(MYSQLI_OPT_CONNECT_TIMEOUT, 5);
        $db->ssl_set(null, null, null, null, null);
        // @ กัน warning หลุดออกหน้าจอ ซึ่งทำให้หน้าอื่นตั้งค่า session ไม่ได้
        if (!@$db->real_connect($host, $user, $pass, $name, $port, null, MYSQLI_CLIENT_SSL)) {
            throw new RuntimeException((string)mysqli_connect_error());
        }
        $db->set_charset('utf8mb4');

        // สร้างตารางให้อัตโนมัติถ้ายังไม่มี (ปลอดภัย รันซ้ำได้)
        $db->query(
            'CREATE TABLE IF NOT EXISTS php_sessions (
                id VARCHAR(128) NOT NULL,
                data MEDIUMTEXT NOT NULL,
                last_access INT UNSIGNED NOT NULL,
                PRIMARY KEY (id),
                KEY idx_last_access (last_access)
            )'
        );
    } catch (Throwable $e) {
        error_log('session_prepend: DB connect failed, fallback to file sessions: ' . $e->getMessage());
        return;
    }

    ini_set('session.gc_maxlifetime', (string)$lifetime);
    ini_set('session.use_strict_mode', '1');

    // true = ปิด connection/เขียน session ให้เองตอนจบ request
    session_set_save_handler(new MttsDbSessionHandler($db), true);
})();
