<?php

require_once __DIR__ . '/env.php';

class DatabaseUnavailableException extends RuntimeException {}

class Database {
    private $host = "localhost";
    private $db_name = "u653761806_supportb2G";
    private $username = "u653761806_supportb2G";
    private $password = "Eeshani@2016";

    public $conn;

    public function connect() {
        $this->conn = null;

        $host = getenv('DB_HOST') ?: $this->host;
        $port = getenv('DB_PORT') ?: '3306';
        $name = getenv('DB_NAME') ?: $this->db_name;
        $username = getenv('DB_USER') ?: $this->username;
        $password = getenv('DB_PASSWORD');
        if ($password === false) {
            $password = $this->password;
        }

        try {
            $this->conn = new PDO(
                "mysql:host={$host};port={$port};dbname={$name}",
                $username,
                $password,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
        } catch (PDOException $error) {
            throw new DatabaseUnavailableException('The database is unavailable. Check the API database connection.', 0, $error);
        }

        return $this->conn;
    }
}
?>