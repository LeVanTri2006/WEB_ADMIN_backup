<?php
header('Content-Type: application/json; charset=utf-8');
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET");

include_once "../model/connect_db.php";

try {
    $conn = connectdb();
    
    // Lấy toàn bộ danh sách bàn ăn kèm order hiện tại (nếu có)
    $stmt = $conn->prepare("
        SELECT 
            b.ma_ban, 
            b.ten_ban, 
            b.khu_vuc, 
            b.suc_chua, 
            b.trang_thai,
            h.id_hoa_don as current_order_id,
            h.trang_thai_don as order_status,
            h.tong_tien as order_total,
            (SELECT COUNT(*) FROM chi_tiet_hoa_don WHERE id_hoa_don = h.id_hoa_don) as item_count
        FROM ban_an b
        LEFT JOIN hoa_don h ON b.ma_ban = h.ma_ban 
            AND h.trang_thai_don NOT IN ('hoan_thanh', 'huy')
        ORDER BY b.khu_vuc, b.ma_ban
    ");
    $stmt->execute();
    
    $tables = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Chuẩn hóa dữ liệu JSON để khớp với Model bên Android Studio
    $formattedTables = array_map(function($table) {
        return [
            "ma_ban" => $table['ma_ban'],
            "ten_ban" => $table['ten_ban'],
            "suc_chua" => (int)$table['suc_chua'],
            "trang_thai" => $table['trang_thai'], // "trong", "co_khach", "dat_truoc", "bao_tri"
            
            // Map dữ liệu khu_vuc cho khớp với App Android
            "khu_vuc" => match($table['khu_vuc']) {
                "trong_nha" => "Trong nhà",
                "ngoai_troi" => "Ngoài trời",
                "vip" => "Phòng VIP",
                "bar" => "Quầy Bar",
                default => "Trong nhà"
            },
            
            // ✅ Trả về ID đơn hàng hiện tại (nếu có)
            "currentOrderId" => $table['current_order_id'] ?? "",
            "orderStatus" => $table['order_status'] ?? "",
            "orderTotal" => (int)($table['order_total'] ?? 0),
            "itemCount" => (int)($table['item_count'] ?? 0)
        ];
    }, $tables);

    // Trả về JSON chuẩn
    echo json_encode([
        "status" => "success",
        "data" => $formattedTables
    ]);

} catch (Exception $e) {
    echo json_encode([
        "status" => "error",
        "message" => "Lỗi truy xuất CSDL: " . $e->getMessage()
    ]);
}
?>
