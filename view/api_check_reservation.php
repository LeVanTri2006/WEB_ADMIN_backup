<?php
header('Content-Type: application/json; charset=utf-8');
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET");

include_once "../model/connect_db.php";

$id = $_GET['id'] ?? '';

if (empty($id)) {
    echo json_encode(["status" => "error", "message" => "Thiếu mã đặt chỗ"]);
    exit();
}

try {
    $conn = connectdb();
    $sql = "SELECT trang_thai FROM dat_ban WHERE ma_dat_cho = ?";
    $stmt = $conn->prepare($sql);
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($row) {
        echo json_encode([
            "status" => "success",
            "trang_thai" => $row['trang_thai']
        ]);
    } else {
        echo json_encode(["status" => "error", "message" => "Không tìm thấy"]);
    }
} catch (Exception $e) {
    echo json_encode(["status" => "error", "message" => $e->getMessage()]);
}
?>
