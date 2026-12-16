<?php
class Database {
    private $host = "localhost";
    private $db_name = "u653761806_supportb2G";
    private $username = "u653761806_supportb2G";
    private $password = "Eeshani@2016";

    public $conn;

    public function connect() {
        $this->conn = null;

        try {
            $this->conn = new PDO(
                "mysql:host=" . $this->host . ";dbname=" . $this->db_name,
                $this->username,
                $this->password
            );
            $this->conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $offset = (new DateTimeImmutable('now',new DateTimeZone('America/New_York')))->format('P');
            $this->conn->exec("SET time_zone = '+00:00', @crm_et_offset = '$offset', @crm_actor = " . ((int)($GLOBALS['crm_actor'] ?? 0) ?: 'NULL'));
        } catch(PDOException $e) {
            echo "Connection Error: " . $e->getMessage();
        }

        return $this->conn;
    }
}
?>