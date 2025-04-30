<?php
$host = 'localhost';
$dbname = 'kmkzclan_energy';
$username = 'kmkzclan_energy'; // Altere para seu usuário
$password = 'energy@1103'; // Altere para sua senha

try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname", $username, $password);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    echo "Erro de conexão: " . $e->getMessage();
}
?>