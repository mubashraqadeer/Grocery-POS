<?php
// db_connect.php - Simple Database Connection
class Database {
    private $host = 'localhost';
    private $user = 'root';
    private $pass = '';
    private $dbname = 'grocery_pos';
    public $pdo;
    
    public function __construct() {
        try {
            $this->pdo = new PDO(
                "mysql:host={$this->host};dbname={$this->dbname};charset=utf8mb4",
                $this->user,
                $this->pass,
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false
                ]
            );
        } catch(PDOException $e) {
            die("Database connection failed: " . $e->getMessage());
        }
    }
}

// Create connection
$database = new Database();
$pdo = $database->pdo;

// Test connection
try {
    // Simple test query
    $stmt = $pdo->query("SELECT 1");
    // Connection is working
} catch(PDOException $e) {
    die("Database error: " . $e->getMessage());
}
?>