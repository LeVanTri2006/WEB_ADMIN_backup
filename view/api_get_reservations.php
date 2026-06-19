<?php
header('Content-Type: application/json; charset=utf-8');
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET");

include_once "../model/connect_db.php";

try {
    $conn = connectdb();
    
    try {
        $conn->exec("ALTER TABLE dat_ban ADD COLUMN ngay_tao TIMESTAMP DEFAULT CURRENT_TIMESTAMP");
    } catch (Exception $e) {}
    
    // Tự động hủy đặt bàn chờ thanh toán quá 10 phút
    try {
        $stmtCancel = $conn->prepare("
            UPDATE dat_ban 
            SET trang_thai = 'CANCELLED'
            WHERE trang_thai = 'WAITING_PAYMENT' 
            AND TIMESTAMPDIFF(MINUTE, ngay_tao, NOW()) >= 10
        ");
        $stmtCancel->execute();
    } catch (Exception $e) {}
    
    $user_id = $_GET['user_id'] ?? '';
    
    if (!empty($user_id)) {
        $sql = "SELECT * FROM dat_ban WHERE ma_nguoi_dung = ? ORDER BY thoi_gian DESC";
        $stmt = $conn->prepare($sql);
        $stmt->execute([$user_id]);
    } else {
        $sql = "SELECT * FROM dat_ban ORDER BY thoi_gian DESC";
        $stmt = $conn->prepare($sql);
        $stmt->execute();
    }
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $data = [];
    foreach ($rows as $row) {
        $data[] = [
            "ma_dat_cho"    => $row['ma_dat_cho'],
            "ma_nguoi_dung" => $row['ma_nguoi_dung'],
            "ho_ten"        => $row['ho_ten'],
            "so_dien_thoai" => $row['so_dien_thoai'],
            "ma_chi_nhanh"  => $row['ma_chi_nhanh'],
            "thoi_gian"     => $row['thoi_gian'],
            "so_nguoi"      => (int)$row['so_nguoi'],
            "khu_vuc"       => $row['khu_vuc'],
            "ghi_chu"       => $row['ghi_chu'],
            "trang_thai"    => $row['trang_thai'],
            "tien_dat_coc"  => (int)$row['tien_dat_coc']
        ];
    }

    echo json_encode([
        "status" => "success",
        "data" => $data
    ]);

} catch (Exception $e) {
    echo json_encode([
        "status" => "error",
        "message" => "Lỗi CSDL hoặc Bảng dat_ban chưa tồn tại: " . $e->getMessage()
    ]);
}
?>
