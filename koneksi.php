<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

$host = "gateway01.ap-southeast-1.prod.aws.tidbcloud.com";
$port = 4000;
$user = "jX3FQHcfN3G92qW.root";
$pass = "xjzQiQTn0AdWXXWf";
$db   = "bpjs";

$conn = mysqli_init();

if (!$conn) {
    die("Gagal inisialisasi MySQLi");
}

// Set SSL jika fungsi tersedia
if (function_exists('mysqli_ssl_set')) {
    mysqli_ssl_set($conn, NULL, NULL, NULL, NULL, NULL);
}

$berhasil = @mysqli_real_connect(
    $conn,
    $host,
    $user,
    $pass,
    $db,
    $port,
    NULL,
    defined('MYSQLI_CLIENT_SSL') ? MYSQLI_CLIENT_SSL : 0
);

if (!$berhasil) {
    die("Gagal konek ke TiDB Cloud (" . mysqli_connect_errno() . "): " . mysqli_connect_error());
}

mysqli_set_charset($conn, "utf8mb4");
?>