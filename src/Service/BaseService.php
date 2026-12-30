<?php
namespace App\Service;

use App\Core\Database;
use PDO;

abstract class BaseService
{
    protected PDO $db;
    public function __construct() { $this->db = Database::pdo(); }

    /** Jalankan $fn di dalam transaksi database (rollback otomatis bila gagal). */
    protected function tx(callable $fn)
    {
        $this->db->beginTransaction();
        try {
            $r = $fn($this->db);
            $this->db->commit();
            return $r;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }
}
