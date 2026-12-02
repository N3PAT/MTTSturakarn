<?php
// db_session_handler.php
class MySqlSessionHandler implements SessionHandlerInterface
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
        $stmt = $this->db->prepare("SELECT data FROM php_sessions WHERE id = ? LIMIT 1");
        if (!$stmt) {
            return '';
        }
        $stmt->bind_param('s', $id);
        $stmt->execute();
        $res = $stmt->get_result();
        $row = $res ? $res->fetch_assoc() : null;
        $stmt->close();

        return $row ? (string)$row['data'] : '';
    }

    public function write(string $id, string $data): bool
    {
        $now = time();
        $stmt = $this->db->prepare(
            "INSERT INTO php_sessions (id, data, last_access) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE data = VALUES(data), last_access = VALUES(last_access)"
        );
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('ssi', $id, $data, $now);
        $ok = $stmt->execute();
        $stmt->close();

        return (bool)$ok;
    }

    public function destroy(string $id): bool
    {
        $stmt = $this->db->prepare("DELETE FROM php_sessions WHERE id = ?");
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('s', $id);
        $ok = $stmt->execute();
        $stmt->close();

        return (bool)$ok;
    }

    public function gc(int $max_lifetime): int|false
    {
        $oldest = time() - $max_lifetime;
        $stmt = $this->db->prepare("DELETE FROM php_sessions WHERE last_access < ?");
        if (!$stmt) {
            return 0;
        }
        $stmt->bind_param('i', $oldest);
        $stmt->execute();
        $deleted = $stmt->affected_rows;
        $stmt->close();

        return $deleted >= 0 ? $deleted : 0;
    }
}
