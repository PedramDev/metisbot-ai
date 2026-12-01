<?php
final class MetisBot_Shared_Wpdb {
    public $options = 'wp_options';
    public $prefix = 'wp_';
    public $insert_id = 0;
    public $last_error = '';
    private $file;
    private $lastInsertId = 0;

    public function __construct($file) {
        $this->file = $file;
        if (!is_file($file)) {
            file_put_contents($file, json_encode(self::empty_state()));
        }
    }

    private static function empty_state() {
        return array(
            'config' => array(),
            'runtime' => array(),
            'locks' => array(),
            'counters' => array(),
            'queue' => array(),
            'sync' => array(),
            'next_id' => 1,
        );
    }

    private static function normalize_state($state) {
        if (!is_array($state)) {
            $state = array();
        }
        return array_merge(self::empty_state(), $state);
    }

    public function esc_like($value) { return addcslashes((string) $value, '_%\\'); }
    public function prepare($query, ...$args) {
        if (count($args) === 1 && is_array($args[0])) { $args = $args[0]; }
        return array('q' => $query, 'a' => $args);
    }

    private function tx(callable $fn) {
        $fh = fopen($this->file, 'c+');
        if (!$fh) { throw new RuntimeException('shared state open failed'); }
        flock($fh, LOCK_EX);
        rewind($fh);
        $raw = stream_get_contents($fh);
        $state = self::normalize_state($raw ? json_decode($raw, true) : array());
        $result = $fn($state);
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, json_encode($state));
        fflush($fh);
        flock($fh, LOCK_UN);
        fclose($fh);
        return $result;
    }

    private function ro(callable $fn) {
        $fh = fopen($this->file, 'c+');
        if (!$fh) { throw new RuntimeException('shared state open failed'); }
        flock($fh, LOCK_SH);
        rewind($fh);
        $raw = stream_get_contents($fh);
        $state = self::normalize_state($raw ? json_decode($raw, true) : array());
        $result = $fn($state);
        flock($fh, LOCK_UN);
        fclose($fh);
        return $result;
    }

    public function query($prepared) {
        $q = $prepared['q'];
        $a = $prepared['a'];

        // Metis-owned config upsert.
        if (strpos($q, 'INSERT INTO %i (config_key, config_value, updated_at_gmt) VALUES') !== false) {
            $key = (string) ($a[1] ?? '');
            $value = (string) ($a[2] ?? '');
            return $this->tx(function (&$s) use ($key, $value) {
                $s['config'][$key] = $value;
                return 1;
            });
        }

        // Metis-owned runtime-state upsert.
        if (strpos($q, 'INSERT INTO %i (state_key, state_value, expires_at_gmt, updated_at_gmt) VALUES') !== false) {
            $key = (string) ($a[1] ?? '');
            $value = (string) ($a[2] ?? '');
            $expires = $a[3] ?? null;
            $updated = (string) ($a[4] ?? '');
            return $this->tx(function (&$s) use ($key, $value, $expires, $updated) {
                $s['runtime'][$key] = array(
                    'state_value' => $value,
                    'expires_at_gmt' => $expires,
                    'updated_at_gmt' => $updated,
                );
                return 1;
            });
        }

        // Generic Metis-owned config/runtime deletion.
        if (strpos($q, 'DELETE FROM %i WHERE %i = %s') !== false) {
            $table = (string) ($a[0] ?? '');
            $key = (string) ($a[2] ?? '');
            return $this->tx(function (&$s) use ($table, $key) {
                if (substr($table, -12) === 'metis_config') {
                    unset($s['config'][$key]);
                } elseif (substr($table, -19) === 'metis_runtime_state') {
                    unset($s['runtime'][$key]);
                }
                return 1;
            });
        }

        // Metis lock acquisition.
        if (strpos($q, 'INSERT IGNORE INTO %i (lock_key, token, expires_at, heartbeat_at, updated_at_gmt) VALUES') !== false) {
            $key = (string) ($a[1] ?? '');
            $token = (string) ($a[2] ?? '');
            $expires = (int) ($a[3] ?? 0);
            $heartbeat = (int) ($a[4] ?? 0);
            $updated = (string) ($a[5] ?? '');
            return $this->tx(function (&$s) use ($key, $token, $expires, $heartbeat, $updated) {
                if (isset($s['locks'][$key])) { return 0; }
                $s['locks'][$key] = array(
                    'lock_key' => $key,
                    'token' => $token,
                    'expires_at' => $expires,
                    'heartbeat_at' => $heartbeat,
                    'updated_at_gmt' => $updated,
                );
                return 1;
            });
        }

        // CAS takeover of an expired Metis lock.
        if (strpos($q, 'UPDATE %i SET token = %s, expires_at = %d, heartbeat_at = %d, updated_at_gmt = %s WHERE lock_key = %s AND token = %s AND expires_at = %d') !== false) {
            $newToken = (string) ($a[1] ?? '');
            $newExpires = (int) ($a[2] ?? 0);
            $heartbeat = (int) ($a[3] ?? 0);
            $updated = (string) ($a[4] ?? '');
            $key = (string) ($a[5] ?? '');
            $oldToken = (string) ($a[6] ?? '');
            $oldExpires = (int) ($a[7] ?? 0);
            return $this->tx(function (&$s) use ($newToken, $newExpires, $heartbeat, $updated, $key, $oldToken, $oldExpires) {
                if (!isset($s['locks'][$key])) { return 0; }
                $row = $s['locks'][$key];
                if ((string) ($row['token'] ?? '') !== $oldToken || (int) ($row['expires_at'] ?? 0) !== $oldExpires) { return 0; }
                $s['locks'][$key] = array_merge($row, array(
                    'token' => $newToken,
                    'expires_at' => $newExpires,
                    'heartbeat_at' => $heartbeat,
                    'updated_at_gmt' => $updated,
                ));
                return 1;
            });
        }

        // Token-scoped lock renewal.
        if (strpos($q, 'UPDATE %i SET expires_at = %d, heartbeat_at = %d, updated_at_gmt = %s WHERE lock_key = %s AND token = %s') !== false) {
            $expires = (int) ($a[1] ?? 0);
            $heartbeat = (int) ($a[2] ?? 0);
            $updated = (string) ($a[3] ?? '');
            $key = (string) ($a[4] ?? '');
            $token = (string) ($a[5] ?? '');
            return $this->tx(function (&$s) use ($expires, $heartbeat, $updated, $key, $token) {
                if (!isset($s['locks'][$key]) || (string) ($s['locks'][$key]['token'] ?? '') !== $token) { return 0; }
                $s['locks'][$key]['expires_at'] = $expires;
                $s['locks'][$key]['heartbeat_at'] = $heartbeat;
                $s['locks'][$key]['updated_at_gmt'] = $updated;
                return 1;
            });
        }

        // Token-scoped release.
        if (strpos($q, 'DELETE FROM %i WHERE lock_key = %s AND token = %s') !== false) {
            $key = (string) ($a[1] ?? '');
            $token = (string) ($a[2] ?? '');
            return $this->tx(function (&$s) use ($key, $token) {
                if (!isset($s['locks'][$key]) || (string) ($s['locks'][$key]['token'] ?? '') !== $token) { return 0; }
                unset($s['locks'][$key]);
                return 1;
            });
        }

        if (trim($q) === 'DELETE FROM %i') {
            return $this->tx(function (&$s) {
                $count = count($s['locks']);
                $s['locks'] = array();
                return $count;
            });
        }

        // Counter seed.
        if (strpos($q, 'INSERT INTO %i (counter_key, counter_value, updated_at_gmt) VALUES (%s, %d, %s) ON DUPLICATE KEY UPDATE counter_value = GREATEST') !== false) {
            $key = (string) ($a[1] ?? '');
            $value = (int) ($a[2] ?? 0);
            return $this->tx(function (&$s) use ($key, $value) {
                $s['counters'][$key] = max((int) ($s['counters'][$key] ?? 0), $value);
                return 1;
            });
        }

        // Atomic counter allocation. LAST_INSERT_ID is process-local, while the increment is shared-state atomic.
        if (strpos($q, 'INSERT INTO %i (counter_key, counter_value, updated_at_gmt) VALUES (%s, LAST_INSERT_ID(1), %s) ON DUPLICATE KEY UPDATE counter_value = LAST_INSERT_ID(counter_value + 1)') !== false) {
            $key = (string) ($a[1] ?? '');
            $next = $this->tx(function (&$s) use ($key) {
                $n = ((int) ($s['counters'][$key] ?? 0)) + 1;
                $s['counters'][$key] = $n;
                return $n;
            });
            $this->lastInsertId = (int) $next;
            usleep(150000);
            return 1;
        }

        // Queue latest-wins upsert.
        if (strpos($q, 'ON DUPLICATE KEY UPDATE') !== false && strpos($q, 'event_cursor=VALUES(event_cursor)') !== false) {
            [$cursor, $key, $event, $type, $objectId, $parentId, $available, $payload, $created, $updated] = $a;
            return $this->tx(function (&$s) use ($cursor, $key, $event, $type, $objectId, $parentId, $available, $payload, $created, $updated) {
                if (isset($s['queue'][$key])) { $id = (int) $s['queue'][$key]['id']; }
                else { $id = (int) $s['next_id']++; }
                $s['queue'][$key] = array(
                    'id' => $id,
                    'event_cursor' => (int) $cursor,
                    'dedupe_key' => (string) $key,
                    'event_name' => (string) $event,
                    'object_type' => (string) $type,
                    'object_id' => (int) $objectId,
                    'parent_id' => (int) $parentId,
                    'status' => 'pending',
                    'attempts' => 0,
                    'available_at_gmt' => (string) $available,
                    'locked_until_gmt' => null,
                    'last_error' => null,
                    'payload' => (string) $payload,
                    'created_at_gmt' => (string) $created,
                    'updated_at_gmt' => (string) $updated,
                    'sent_at_gmt' => null,
                );
                $this->insert_id = $id;
                return 1;
            });
        }

        throw new RuntimeException('Unhandled query: ' . $q);
    }

    public function get_var($prepared) {
        if (is_string($prepared) && trim($prepared) === 'SELECT LAST_INSERT_ID()') { return $this->lastInsertId; }
        $q = $prepared['q'];
        $a = $prepared['a'];

        if (strpos($q, 'SELECT %i FROM %i WHERE %i = %s LIMIT 1') !== false) {
            $field = (string) ($a[0] ?? '');
            $table = (string) ($a[1] ?? '');
            $key = (string) ($a[3] ?? '');
            return $this->ro(function ($s) use ($field, $table, $key) {
                if ($field === 'config_value' || substr($table, -12) === 'metis_config') { return $s['config'][$key] ?? null; }
                return null;
            });
        }

        if (strpos($q, 'SELECT counter_value FROM %i WHERE counter_key = %s LIMIT 1') !== false) {
            $key = (string) ($a[1] ?? '');
            return $this->ro(fn($s) => $s['counters'][$key] ?? null);
        }

        if (strpos($q, 'SHOW TABLES LIKE %s') !== false) { return null; }

        if (strpos($q, 'SELECT dedupe_key FROM %i WHERE id=%d AND event_cursor=%d') !== false) {
            $id = (int) ($a[1] ?? 0);
            $cursor = (int) ($a[2] ?? 0);
            return $this->ro(function ($s) use ($id, $cursor) {
                foreach ($s['queue'] as $row) {
                    if ((int) $row['id'] === $id && (int) $row['event_cursor'] === $cursor) { return $row['dedupe_key']; }
                }
                return null;
            });
        }

        throw new RuntimeException('Unhandled get_var: ' . $q);
    }

    public function get_row($prepared, $output = null) {
        $q = $prepared['q'];
        $a = $prepared['a'];

        if (strpos($q, 'SELECT state_value, expires_at_gmt FROM %i WHERE state_key = %s LIMIT 1') !== false) {
            $key = (string) ($a[1] ?? '');
            return $this->ro(function ($s) use ($key) { return $s['runtime'][$key] ?? null; });
        }

        if (strpos($q, 'SELECT token, expires_at FROM %i WHERE lock_key = %s LIMIT 1') !== false) {
            $key = (string) ($a[1] ?? '');
            return $this->ro(function ($s) use ($key) {
                if (!isset($s['locks'][$key])) { return null; }
                return array('token' => $s['locks'][$key]['token'], 'expires_at' => $s['locks'][$key]['expires_at']);
            });
        }

        if (strpos($q, "WHERE id=%d AND status='failed'") !== false) {
            $id = (int) ($a[1] ?? 0);
            return $this->ro(function ($s) use ($id) {
                foreach ($s['queue'] as $row) {
                    if ((int) $row['id'] === $id && ($row['status'] ?? '') === 'failed') { return $row; }
                }
                return null;
            });
        }

        return null;
    }

    public function get_results($prepared, $output = null) {
        $q = $prepared['q'];
        $a = $prepared['a'];
        if (strpos($q, "WHERE status='failed' ORDER BY event_cursor ASC") !== false) {
            $limit = strpos($q, 'LIMIT %d') !== false ? (int) ($a[1] ?? 1000) : PHP_INT_MAX;
            return $this->ro(function ($s) use ($limit) {
                $rows = array_values(array_filter($s['queue'], fn($r) => ($r['status'] ?? '') === 'failed'));
                usort($rows, fn($x, $y) => (int) $x['event_cursor'] <=> (int) $y['event_cursor']);
                return array_slice($rows, 0, $limit);
            });
        }
        return array();
    }

    public function update($table, $data, $where, $format = null, $whereFormat = null) {
        $isSync = ((string) $table) === $this->prefix . 'metis_sync_state';
        return $this->tx(function (&$s) use ($where, $data, $isSync) {
            $bucket = $isSync ? 'sync' : 'queue';
            foreach ($s[$bucket] as $key => $row) {
                $ok = true;
                foreach ($where as $column => $value) {
                    if (!array_key_exists($column, $row) || (string) $row[$column] !== (string) $value) { $ok = false; break; }
                }
                if ($ok) {
                    $s[$bucket][$key] = array_merge($row, $data);
                    return 1;
                }
            }
            return 0;
        });
    }

    public function insert($table, $data, $format = null) { return 1; }

    // Retained only so legacy WordPress helpers in a child process can read unrelated core options.
    // The concurrency suite does not store Metis-owned state here.
    public function optionGet($key, $default = false) { return $default; }
    public function optionSet($key, $value) { throw new RuntimeException('Metis concurrency harness forbids wp_options writes'); }
    public function optionDelete($key) { throw new RuntimeException('Metis concurrency harness forbids wp_options writes'); }
    public function state() { return $this->ro(fn($s) => $s); }
}
