<?php
header('Content-Type: application/json; charset=utf-8');

// ==== BẢO MẬT WEBHOOK ====
// Lấy Secret Key từ file cấu hình connect_db.php
require_once __DIR__ . '/../model/connect_db.php';
$WEBHOOK_SECRET_TOKEN = defined('SEPAY_SECRET_KEY') ? SEPAY_SECRET_KEY : ''; 

// Lấy Token do SePay gửi kèm (Ưu tiên Header, sau đó đến Query String ?token=)
$authorizationToken = '';
if (isset($_GET['token'])) {
    $authorizationToken = $_GET['token'];
} elseif (isset($_SERVER['HTTP_AUTHORIZATION'])) {
    $authorizationToken = $_SERVER['HTTP_AUTHORIZATION'];
} elseif (isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
    $authorizationToken = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
} elseif (function_exists('getallheaders')) {
    $headers = getallheaders();
    $authorizationToken = $headers['Authorization'] ?? ($headers['authorization'] ?? '');
}

// Bật bảo mật: Kiểm tra xem mã gửi sang có khớp với Secret Key không
$authorizationToken = trim($authorizationToken);
$expectedToken = trim($WEBHOOK_SECRET_TOKEN);

// Debug log (Bạn có thể xem trong file error_log của server)
error_log("WEBHOOK_PAYMENT: Token nhan: [" . $authorizationToken . "]"); 
error_log("WEBHOOK_PAYMENT: Token mong doi: [" . $expectedToken . "]");

if ($expectedToken !== '' && $authorizationToken !== "Bearer " . $expectedToken && $authorizationToken !== $expectedToken) {
    error_log("WEBHOOK_PAYMENT: Sai Token bao mat! Khong khop.");
    http_response_code(403);
    echo json_encode([
        "success" => false, 
        "message" => "Sai Token bảo mật",
        "debug_token_received" => substr($authorizationToken, 0, 5) . "..." // Chỉ trả về 1 ít để debug
    ]);
    exit();
}
// ==========================

// Nếu dùng SePay hoặc Casso, Webhook sẽ POST data dạng JSON vào file này
$input = file_get_contents("php://input");
error_log("WEBHOOK_PAYMENT: Nhận được dữ liệu: " . $input);

$data = json_decode($input, true);

// Lấy nội dung chuyển khoản để tìm Mã đơn hàng
$noiDungCK = '';
if (isset($data['content'])) {
    // SePay standard format
    $noiDungCK = strtoupper($data['content']);
} elseif (isset($data['data']['content'])) {
    // Sometimes SePay wraps in data
    $noiDungCK = strtoupper($data['data']['content']); 
} elseif (isset($data['data'][0]['description'])) {
    // Casso standard format
    $noiDungCK = strtoupper($data['data'][0]['description']);
} elseif (isset($data['description'])) {
    $noiDungCK = strtoupper($data['description']);
} else {
    // Fallback
    $noiDungCK = strtoupper(json_encode($data)); 
}

// Lấy số tiền chuyển khoản để kiểm tra (tuỳ chọn)
$soTienCK = 0;
if (isset($data['transferAmount'])) {
    $soTienCK = $data['transferAmount']; // SePay
} elseif (isset($data['data'][0]['amount'])) {
    $soTienCK = $data['data'][0]['amount']; // Casso
}

require_once __DIR__ . '/../model/connect_db.php';
$conn = connectdb();

// Tìm kiếm orderId trong CSDL khớp với nội dung chuyển khoản
// Giả sử mã đơn hàng trong CSDL là ORD12345, và khách nhập nội dung là ORD12345
// Bạn cần code Logic bóc tách mã đơn hàng dựa theo Prefix bạn sinh ra trên App
// Ví dụ App sinh ra nội dung chuyển khoản: DONHANG_171542... -> Mã đơn hàng nằm ở đâu đó.
// Ở đây mình ví dụ dùng truy vấn LIKE hoặc bạn lưu cột noi_dung_chuyen_khoan lúc tạo đơn.

// Lấy danh sách các đơn hàng đang chờ thanh toán
$stmt = $conn->query("SELECT id_hoa_don, tong_tien, ma_ban, trang_thai_don FROM hoa_don WHERE trang_thai_thanh_toan IS NULL OR trang_thai_thanh_toan != 'da_thanh_toan'");
$pendingOrders = $stmt->fetchAll(PDO::FETCH_ASSOC);

$matchedOrderId = null;
$matchedReservationId = null;
$matchedOrderMaBan = null;
$matchedOrderStatus = null;

// 1. Kiểm tra đơn hàng (hoa_don)
foreach ($pendingOrders as $order) {
    if (strpos($noiDungCK, strtoupper($order['id_hoa_don'])) !== false) {
        $matchedOrderId = $order['id_hoa_don'];
        $matchedOrderMaBan = $order['ma_ban'];
        $matchedOrderStatus = $order['trang_thai_don'];
        break;
    }
}

// 2. Kiểm tra đặt bàn (dat_ban)
if (!$matchedOrderId) {
    $stmtRes = $conn->query("SELECT ma_dat_cho FROM dat_ban WHERE trang_thai IN ('WAITING_PAYMENT', 'PENDING')");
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
    
    require_once __DIR__ . '/../model/kho.php';
    
    // Nếu đơn hàng đang ở trạng thái 'cho_thanh_toan', thanh toán xong sẽ chuyển sang 'cho_bep' để bếp nấu.
    // Ngược lại (thanh toán khi đã ăn xong), thì chuyển thành 'hoan_thanh'.
    $newStatus = ($matchedOrderStatus === 'cho_thanh_toan') ? 'cho_bep' : 'hoan_thanh';

    // Cập nhật CSDL
    $updateStmt = $conn->prepare("UPDATE hoa_don SET trang_thai_don = ?, trang_thai_thanh_toan = 'da_thanh_toan', thoi_gian_thanh_toan = NOW(), phuong_thuc_thanh_toan = 'qr' WHERE id_hoa_don = ?");
    $updateStmt->execute([$newStatus, $matchedOrderId]);
    
    if ($matchedOrderMaBan && $matchedOrderMaBan !== 'Online') {
        $stmtUpdateTable = $conn->prepare("UPDATE ban_an SET trang_thai = 'trong' WHERE ma_ban = ?");
        $stmtUpdateTable->execute([$matchedOrderMaBan]);
    }

    if (function_exists('tru_kho_theo_don_hang')) {
        tru_kho_theo_don_hang($conn, $matchedOrderId);
    }
    
    // Gửi tín hiệu Firebase để App chuyển trang ngay lập tức
    triggerFirebasePaymentUpdate($matchedOrderId);
    
    // Cập nhật trạng thái bàn trên Web Admin
    triggerFirebaseTableUpdate();
    triggerFirebaseKitchenUpdate();
    
    echo json_encode(["success" => true, "message" => "Xử lý thành công đơn $matchedOrderId", "debug_noidung" => $noiDungCK]);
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
    
    echo json_encode(["success" => true, "message" => "Xử lý thành công đặt bàn $matchedReservationId", "debug_noidung" => $noiDungCK]);
} else {
    error_log("WEBHOOK_PAYMENT: Không tìm thấy đơn hàng/đặt bàn nào khớp với nội dung: $noiDungCK");
    echo json_encode(["success" => false, "message" => "Không tìm thấy giao dịch khớp", "debug_noidung" => $noiDungCK]);
}
?>