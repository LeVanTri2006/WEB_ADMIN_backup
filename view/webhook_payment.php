<?php
header('Content-Type: application/json; charset=utf-8');

// ==== BẢO MẬT WEBHOOK ====
// Lấy Secret Key từ file cấu hình connect_db.php
require_once __DIR__ . '/../model/connect_db.php';
$WEBHOOK_SECRET_TOKEN = SEPAY_SECRET_KEY; 

// Lấy Token do SePay gửi kèm trong Header Authorization
$headers = getallheaders();
$authorizationToken = $headers['Authorization'] ?? ''; 

// Bật bảo mật: Kiểm tra xem mã gửi sang có khớp với Secret Key không
if ($authorizationToken !== "Bearer " . $WEBHOOK_SECRET_TOKEN && $authorizationToken !== $WEBHOOK_SECRET_TOKEN) {
    error_log("WEBHOOK_PAYMENT: Sai Token bảo mật!");
    http_response_code(403);
    echo json_encode(["success" => false, "message" => "Sai Token bảo mật"]);
    exit();
}
// ==========================

// Nếu dùng SePay hoặc Casso, Webhook sẽ POST data dạng JSON vào file này
$input = file_get_contents("php://input");
error_log("WEBHOOK_PAYMENT: Nhận được dữ liệu: " . $input);

$data = json_decode($input, true);

// Xử lý dữ liệu (Ví dụ mẫu chung chung)
// Lấy nội dung chuyển khoản để tìm Mã đơn hàng (VD: DONHANG_123456)
$noiDungCK = '';
if (isset($data['data']['content'])) {
    $noiDungCK = strtoupper($data['data']['content']); // SePay
} elseif (isset($data['description'])) {
    $noiDungCK = strtoupper($data['description']); // Casso
} else {
    // Tùy chỉnh theo định dạng của đối tác
    $noiDungCK = strtoupper(json_encode($data)); 
}

require_once __DIR__ . '/../model/connect_db.php';
$conn = connectdb();

// Tìm kiếm orderId trong CSDL khớp với nội dung chuyển khoản
// Giả sử mã đơn hàng trong CSDL là ORD12345, và khách nhập nội dung là ORD12345
// Bạn cần code Logic bóc tách mã đơn hàng dựa theo Prefix bạn sinh ra trên App
// Ví dụ App sinh ra nội dung chuyển khoản: DONHANG_171542... -> Mã đơn hàng nằm ở đâu đó.
// Ở đây mình ví dụ dùng truy vấn LIKE hoặc bạn lưu cột noi_dung_chuyen_khoan lúc tạo đơn.

// Lấy danh sách các đơn hàng đang chờ thanh toán
$stmt = $conn->query("SELECT id_hoa_don, tong_tien FROM hoa_don WHERE trang_thai_thanh_toan != 'da_thanh_toan'");
$pendingOrders = $stmt->fetchAll(PDO::FETCH_ASSOC);

$matchedOrderId = null;
$matchedReservationId = null;

// 1. Kiểm tra đơn hàng (hoa_don)
foreach ($pendingOrders as $order) {
    if (strpos($noiDungCK, strtoupper($order['id_hoa_don'])) !== false) {
        $matchedOrderId = $order['id_hoa_don'];
        break;
    }
}

// 2. Kiểm tra đặt bàn (dat_ban)
if (!$matchedOrderId) {
    $stmtRes = $conn->query("SELECT ma_dat_cho FROM dat_ban WHERE trang_thai = 'PENDING'");
    $pendingReservations = $stmtRes->fetchAll(PDO::FETCH_ASSOC);
    foreach ($pendingReservations as $res) {
        if (strpos($noiDungCK, strtoupper($res['ma_dat_cho'])) !== false) {
            $matchedReservationId = $res['ma_dat_cho'];
            break;
        }
    }
}

if ($matchedOrderId) {
    error_log("WEBHOOK_PAYMENT: Khớp thành công đơn hàng " . $matchedOrderId);
    
    // Cập nhật CSDL
    $updateStmt = $conn->prepare("UPDATE hoa_don SET trang_thai_thanh_toan = 'da_thanh_toan', thoi_gian_thanh_toan = NOW(), phuong_thuc_thanh_toan = 'qr' WHERE id_hoa_don = ?");
    $updateStmt->execute([$matchedOrderId]);
    
    // Gửi tín hiệu Firebase để App chuyển trang ngay lập tức
    triggerFirebasePaymentUpdate($matchedOrderId);
    
    // Cập nhật trạng thái bàn trên Web Admin
    triggerFirebaseTableUpdate();
    
    echo json_encode(["success" => true, "message" => "Xử lý thành công đơn $matchedOrderId"]);
} elseif ($matchedReservationId) {
    error_log("WEBHOOK_PAYMENT: Khớp thành công đặt bàn " . $matchedReservationId);
    
    $updateStmt = $conn->prepare("UPDATE dat_ban SET trang_thai = 'CONFIRMED' WHERE ma_dat_cho = ?");
    $updateStmt->execute([$matchedReservationId]);
    
    // Gửi tín hiệu Firebase để App (BookingConfirmation) nhận thông báo thanh toán
    triggerFirebasePaymentUpdate($matchedReservationId);
    
    // Gửi tín hiệu Firebase để Web Admin (reservations.php) tự reload
    triggerFirebaseTableUpdate();
    
    // Gửi tín hiệu Firebase để App (MyReservationsScreen) tự refresh danh sách
    triggerFirebaseKitchenUpdate();
    
    echo json_encode(["success" => true, "message" => "Xử lý thành công đặt bàn $matchedReservationId"]);
} else {
    error_log("WEBHOOK_PAYMENT: Không tìm thấy đơn hàng/đặt bàn nào khớp với nội dung: $noiDungCK");
    echo json_encode(["success" => false, "message" => "Không tìm thấy giao dịch khớp"]);
}
?>
