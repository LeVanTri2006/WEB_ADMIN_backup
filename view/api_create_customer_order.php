<?php
header('Content-Type: application/json; charset=utf-8');
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST");
header("Access-Control-Allow-Headers: Content-Type");

require_once __DIR__ . '/../model/connect_db.php';
require_once __DIR__ . '/../model/kho.php';

// Nhận dữ liệu JSON từ request
$input = file_get_contents("php://input");
error_log("CUSTOMER_ORDER_API: Input data: " . $input);

$data = json_decode($input, true);
error_log("CUSTOMER_ORDER_API: Parsed data: " . print_r($data, true));

$id_hoa_don = $data['id_hoa_don'] ?? null;
$phuong_thuc = $data['phuong_thuc_thanh_toan'] ?? 'tien_mat';
$ho_ten = $data['ho_ten'] ?? null;
$so_dien_thoai = $data['so_dien_thoai'] ?? null;
$dia_chi = $data['dia_chi'] ?? null;
$ghi_chu = $data['ghi_chu'] ?? '';
$tong_tien = $data['tong_tien'] ?? 0;
$items_json = $data['items'] ?? '[]';
$noi_dung_chuyen_khoan = $data['noi_dung_chuyen_khoan'] ?? '';

// Parse items from JSON string
$items = json_decode($items_json, true);
if (!is_array($items)) {
    $items = [];
    error_log("CUSTOMER_ORDER_API WARNING: Failed to parse items JSON, using empty array");
}

error_log("CUSTOMER_ORDER_API: id_hoa_don=$id_hoa_don, phuong_thuc=$phuong_thuc, ho_ten=$ho_ten, items_count=" . count($items));

// Generate id_hoa_don if not provided by client
if (!$id_hoa_don) {
    $id_hoa_don = "ORD" . time() . rand(1000, 9999);
    error_log("CUSTOMER_ORDER_API: Generated id_hoa_don=$id_hoa_don");
}

if (!$ho_ten || !$so_dien_thoai || !$dia_chi) {
    error_log("CUSTOMER_ORDER_API ERROR: Missing required fields");
    echo json_encode(["status" => "error", "message" => "Thiếu thông tin bắt buộc"]);
    exit();
}

$ma_nguoi_dung = $data['ma_nguoi_dung'] ?? null;

try {
    $conn = connectdb();
    error_log("CUSTOMER_ORDER_API: Database connected");

    // Bước 1: Tạo đơn hàng mới cho khách hàng online (có lưu ma_nguoi_dung nếu có)
    $stmt = $conn->prepare("
        INSERT INTO hoa_don (id_hoa_don, ma_ban, ma_nguoi_dung, trang_thai_don, trang_thai_thanh_toan, phuong_thuc_thanh_toan, tong_tien)
        VALUES (?, 'Online', ?, ?, ?, ?, ?)
    ");
    
    // Xác định trạng thái dựa trên phương thức thanh toán
    // Nếu chọn QR -> cho_thanh_toan (chưa gửi xuống bếp)
    // Nếu chọn Tiền mặt -> cho_bep (gửi xuống bếp luôn)
    $trang_thai_don = ($phuong_thuc === 'qr') ? 'cho_thanh_toan' : 'cho_bep'; 
    $trang_thai_thanh_toan = 'chua_thanh_toan'; // Chờ webhook cập nhật thành da_thanh_toan
    
    $stmt->execute([
        $id_hoa_don,
        $ma_nguoi_dung,
        $trang_thai_don,
        $trang_thai_thanh_toan,
        $phuong_thuc,
        $tong_tien
    ]);
    
    error_log("CUSTOMER_ORDER_API: Order created with status $trang_thai_don");

    // Bước 2: Insert customer order info vào bảng riêng
    $stmtCustomerInfo = $conn->prepare("
        INSERT INTO customer_order_info (id_hoa_don, ho_ten, so_dien_thoai, dia_chi, ghi_chu)
        VALUES (?, ?, ?, ?, ?)
    ");
    $stmtCustomerInfo->execute([
        $id_hoa_don,
        $ho_ten,
        $so_dien_thoai,
        $dia_chi,
        $ghi_chu
    ]);
    error_log("CUSTOMER_ORDER_API: Customer order info inserted");

    // ✅ FIX: Insert order items
    foreach ($items as $item) {
        $ma_mon_an = $item['ma_mon_an'] ?? null;
        $so_luong = $item['so_luong'] ?? 1;
        $gia_ban = $item['don_gia'] ?? 0; // Map don_gia from Android to gia_ban in database
        
        if ($ma_mon_an) {
            $stmtItem = $conn->prepare("
                INSERT INTO chi_tiet_hoa_don (id_hoa_don, ma_mon_an, so_luong, gia_ban)
                VALUES (?, ?, ?, ?)
            ");
            $stmtItem->execute([$id_hoa_don, $ma_mon_an, $so_luong, $gia_ban]);
        }
    }
    error_log("CUSTOMER_ORDER_API: Inserted " . count($items) . " order items");

    // Bước 3: Nếu thanh toán QR, cập nhật thời gian thanh toán
    if ($phuong_thuc === 'qr') {
        $stmtUpdate = $conn->prepare("
            UPDATE hoa_don 
            SET thoi_gian_thanh_toan = NOW()
            WHERE id_hoa_don = ?
        ");
        $stmtUpdate->execute([$id_hoa_don]);
        error_log("CUSTOMER_ORDER_API: Payment time updated for QR");
    }

    echo json_encode([
        "status" => "success",
        "data" => [
            "id_hoa_don" => $id_hoa_don
        ]
    ]);

} catch (Exception $e) {
    error_log("CUSTOMER_ORDER_API ERROR: " . $e->getMessage());
    echo json_encode([
        "status" => "error",
        "message" => "Lỗi xử lý đơn hàng: " . $e->getMessage()
    ]);
}
?>
