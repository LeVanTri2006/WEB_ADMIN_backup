<?php
header('Content-Type: application/json; charset=utf-8');
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");

// Handle preflight request
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

include_once "../model/connect_db.php";

error_log("KITCHEN_API: api_update_order_status.php called");

// Get JSON input
$inputJSON = file_get_contents('php://input');
$input = json_decode($inputJSON, true);

error_log("KITCHEN_API: Input data: " . $inputJSON);

if (!$input || !isset($input['id_hoa_don']) || !isset($input['trang_thai_don'])) {
    error_log("KITCHEN_API ERROR: Missing required fields");
    echo json_encode([
        "status" => "error",
        "message" => "Dữ liệu không hợp lệ. Thiếu id_hoa_don hoặc trang_thai_don"
    ], JSON_UNESCAPED_UNICODE);
    exit();
}

try {
    $conn = connectdb();
    error_log("KITCHEN_API: Database connected successfully");
    
    $orderId = $input['id_hoa_don'];
    $androidStatus = $input['trang_thai_don'];
    
    error_log("KITCHEN_API: Updating order $orderId to status $androidStatus");
    
    // Map Android status to DB status
    $statusMap = [
        'PENDING' => 'cho_bep',
        'PREPARING' => 'dang_nau',
        'READY' => 'da_xong',
        'COMPLETED' => 'hoan_thanh',
        'CANCELLED' => 'huy'
    ];
    
    $dbStatus = $statusMap[$androidStatus] ?? $androidStatus;
    
    error_log("KITCHEN_API: Mapped status: $androidStatus -> $dbStatus");
    
    // Check if order exists
    $checkStmt = $conn->prepare("SELECT id_hoa_don, trang_thai_don FROM hoa_don WHERE id_hoa_don = ?");
    $checkStmt->execute([$orderId]);
    $existingOrder = $checkStmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$existingOrder) {
        error_log("KITCHEN_API ERROR: Order $orderId not found");
        echo json_encode([
            "status" => "error",
            "message" => "Đơn hàng không tồn tại"
        ], JSON_UNESCAPED_UNICODE);
        exit();
    }
    
    error_log("KITCHEN_API: Current status in DB: " . $existingOrder['trang_thai_don']);
    
    // Update order status
    $updateStmt = $conn->prepare("UPDATE hoa_don SET trang_thai_don = ? WHERE id_hoa_don = ?");
    $updateStmt->execute([$dbStatus, $orderId]);
    
    $affectedRows = $updateStmt->rowCount();
    error_log("KITCHEN_API: Updated $affectedRows row(s)");
    
    // ✅ Update table status based on order status
    // cho_bep, dang_nau -> bàn có khách (co_khach)
    // da_xong, hoan_thanh -> bàn trống (trong)
    if ($dbStatus === 'cho_bep' || $dbStatus === 'dang_nau') {
        $tableUpdateStmt = $conn->prepare("
            UPDATE ban_an 
            SET trang_thai = 'co_khach' 
            WHERE ma_ban = (SELECT ma_ban FROM hoa_don WHERE id_hoa_don = ?)
        ");
        $tableUpdateStmt->execute([$orderId]);
        error_log("KITCHEN_API: Updated table status to 'co_khach'");
        triggerFirebaseTableUpdate();
    } elseif ($dbStatus === 'hoan_thanh' || $dbStatus === 'huy') {
        // Cập nhật trạng thái bàn trống (bỏ set id_hoa_don vì cột đó có thể không tồn tại trong ban_an)
        $tableUpdateStmt = $conn->prepare("
            UPDATE ban_an 
            SET trang_thai = 'trong' 
            WHERE ma_ban = (SELECT ma_ban FROM hoa_don WHERE id_hoa_don = ?)
        ");
        $tableUpdateStmt->execute([$orderId]);
        error_log("KITCHEN_API: Updated table status to 'trong'");
        triggerFirebaseTableUpdate();
        
        // ==== TỰ ĐỘNG TRỪ KHO NGUYÊN LIỆU KHI HOÀN THÀNH ====
        if ($dbStatus === 'hoan_thanh') {
            require_once __DIR__ . '/../model/kho.php';
            if (function_exists('tru_kho_theo_don_hang')) {
                error_log("KITCHEN_API: Calling tru_kho_theo_don_hang for order $orderId");
                $khoResult = tru_kho_theo_don_hang($conn, $orderId);
                error_log("KITCHEN_API: Inventory deduction result: " . ($khoResult ? "success" : "failed"));
            }
        }
    }
    
    // Gửi tín hiệu Firebase cho các thiết bị Bếp và Web Admin
    triggerFirebaseKitchenUpdate();
    
    echo json_encode([
        "status" => "success",
        "message" => "Đã cập nhật trạng thái đơn hàng thành công",
        "orderId" => $orderId,
        "oldStatus" => $existingOrder['trang_thai_don'],
        "newStatus" => $dbStatus
    ], JSON_UNESCAPED_UNICODE);
    
} catch (Exception $e) {
    error_log("KITCHEN_API ERROR: " . $e->getMessage());
    echo json_encode([
        "status" => "error",
        "message" => $e->getMessage()
    ], JSON_UNESCAPED_UNICODE);
}
?>
