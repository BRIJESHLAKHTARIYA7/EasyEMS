<?php
declare(strict_types=1);

require_once __DIR__ . '/vendor/autoload.php';

use Dotenv\Dotenv;

if (file_exists(__DIR__ . '/.env')) {
    $dotenv = Dotenv::createImmutable(__DIR__);
    $dotenv->load();
}

$host = $_ENV['DB_HOST'] ?? '127.0.0.1';
$port = $_ENV['DB_PORT'] ?? '3306';
$dbName = $_ENV['DB_NAME'] ?? 'easyems';
$user = $_ENV['DB_USER'] ?? 'root';
$pass = $_ENV['DB_PASS'] ?? '';

$pdo = new PDO("mysql:host={$host};port={$port};dbname={$dbName};charset=utf8mb4", $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

echo "=== Updating Employee Names to Indian Names ===\n";

// Map of old names to realistic Indian names
$nameMap = [
    'Kevin Bacon' => ['name' => 'Kavita Iyer', 'email' => 'kavita.iyer@easyems.com', 'phone' => '+91 98201 54321'],
    'Julia Roberts' => ['name' => 'Aditya Verma', 'email' => 'aditya.verma@easyems.com', 'phone' => '+91 98112 34567'],
    'Isla Fisher' => ['name' => 'Isha Sharma', 'email' => 'isha.sharma@easyems.com', 'phone' => '+91 98450 12345'],
    'Henry Ford' => ['name' => 'Harshvardhan Patel', 'email' => 'harshvardhan.patel@easyems.com', 'phone' => '+91 98220 98765'],
    'Grace Hopper' => ['name' => 'Gauri Deshmukh', 'email' => 'gauri.deshmukh@easyems.com', 'phone' => '+91 98710 56789'],
    'Frank Miller' => ['name' => 'Farhan Shaikh', 'email' => 'farhan.shaikh@easyems.com', 'phone' => '+91 99301 23456'],
    'Eve Adams' => ['name' => 'Ekta Kapoor', 'email' => 'ekta.kapoor@easyems.com', 'phone' => '+91 98190 87654'],
    'David Miller' => ['name' => 'Deepak Nair', 'email' => 'deepak.nair@easyems.com', 'phone' => '+91 98401 23987'],
    'Carol White' => ['name' => 'Chetan Joshi', 'email' => 'chetan.joshi@easyems.com', 'phone' => '+91 98230 45678'],
    'Bob Smith' => ['name' => 'Bhavin Mehta', 'email' => 'bhavin.mehta@easyems.com', 'phone' => '+91 98920 12345'],
    'Alice Johnson' => ['name' => 'Ananya Sen', 'email' => 'ananya.sen@easyems.com', 'phone' => '+91 98310 98765'],
    'John Doe' => ['name' => 'Rohan Gupta', 'email' => 'rohan.gupta@easyems.com', 'phone' => '+91 98101 23456'],
    'Jane Smith' => ['name' => 'Pooja Agarwal', 'email' => 'pooja.agarwal@easyems.com', 'phone' => '+91 98210 65432'],
    'Test Employee' => ['name' => 'Vikram Malhotra', 'email' => 'vikram.malhotra@easyems.com', 'phone' => '+91 98451 23456'],
    'Default Employee' => ['name' => 'Siddharth Rao', 'email' => 'employee@easyems.com', 'phone' => '+91 98111 22334']
];

// Fallback pool of authentic Indian names for any others
$indianNamesPool = [
    ['name' => 'Arjun Reddy', 'email' => 'arjun.reddy@easyems.com', 'phone' => '+91 98490 12345'],
    ['name' => 'Priya Nair', 'email' => 'priya.nair@easyems.com', 'phone' => '+91 98470 54321'],
    ['name' => 'Rajesh Kulkarni', 'email' => 'rajesh.kulkarni@easyems.com', 'phone' => '+91 98221 67890'],
    ['name' => 'Sneha Mukherjee', 'email' => 'sneha.mukherjee@easyems.com', 'phone' => '+91 98300 11223'],
    ['name' => 'Varun Chawla', 'email' => 'varun.chawla@easyems.com', 'phone' => '+91 98100 44556'],
    ['name' => 'Meera Nambiar', 'email' => 'meera.nambiar@easyems.com', 'phone' => '+91 98460 77889'],
    ['name' => 'Karan Singhania', 'email' => 'karan.singhania@easyems.com', 'phone' => '+91 98200 99001'],
    ['name' => 'Divya Ranganathan', 'email' => 'divya.r@easyems.com', 'phone' => '+91 98410 33445'],
    ['name' => 'Amitabh Saxena', 'email' => 'amitabh.saxena@easyems.com', 'phone' => '+91 98180 55667'],
    ['name' => 'Neha Choudhury', 'email' => 'neha.choudhury@easyems.com', 'phone' => '+91 98330 66778'],
    ['name' => 'Tanvi Bhatt', 'email' => 'tanvi.bhatt@easyems.com', 'phone' => '+91 98240 88990'],
    ['name' => 'Manish Pillai', 'email' => 'manish.pillai@easyems.com', 'phone' => '+91 98480 22334']
];

$poolIndex = 0;
$stmt = $pdo->query("SELECT id, full_name, email, role FROM users WHERE role != 'admin'");
$users = $stmt->fetchAll();

$updateStmt = $pdo->prepare("UPDATE users SET full_name = :fn, email = :em, phone = :ph WHERE id = :id");

foreach ($users as $u) {
    $currentName = trim($u['full_name']);
    if (isset($nameMap[$currentName])) {
        $new = $nameMap[$currentName];
    } else {
        $new = $indianNamesPool[$poolIndex % count($indianNamesPool)];
        $poolIndex++;
    }

    try {
        $updateStmt->execute([
            ':fn' => $new['name'],
            ':em' => $new['email'],
            ':ph' => $new['phone'],
            ':id' => $u['id']
        ]);
        echo "Updated [ID: {$u['id']}]: '{$currentName}' -> '{$new['name']}' ({$new['email']})\n";
    } catch (Exception $e) {
        // In case email conflict, append id
        $uniqueEmail = str_replace('@', "{$u['id']}@", $new['email']);
        $updateStmt->execute([
            ':fn' => $new['name'],
            ':em' => $uniqueEmail,
            ':ph' => $new['phone'],
            ':id' => $u['id']
        ]);
        echo "Updated [ID: {$u['id']}]: '{$currentName}' -> '{$new['name']}' ({$uniqueEmail})\n";
    }
}

// Update Admin name if desired
$adminUpdate = $pdo->prepare("UPDATE users SET full_name = 'Rajesh Kumar (Administrator)' WHERE role = 'admin'");
$adminUpdate->execute();

echo "\n=== All Employee Names Successfully Updated to Indian Names! ===\n";
