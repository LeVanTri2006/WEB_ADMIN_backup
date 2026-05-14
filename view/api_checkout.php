<?php
header('Content-Type: application/json; charset=utf-8');
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST");
header("Access-Control-Allow-Headers: Content-Type");

require_once __DIR__ . '/../model/connect_db.php';
require_once __DIR__ . '/../model/kho.php';

// Nhận dữ liệu JSON từ request
$input = file_get_contents("php://input");
error_log("PAYMENT_API: Input data: " . $input);

$data = json_decode($input, true);

$id_hoa_don = $data['id_hoa_don'] ?? null;
$phuong_thuc = $data['phuong_thuc_thanh_toan'] ?? 'tien_mat';

error_log("PAYMENT_API: id_hoa_don=$id_hoa_don, phuong_thuc=$phuong_thuc");

if (!$id_hoa_don) {
    error_log("PAYMENT_API ERROR: Missing id_hoa_don");
    echo json_encode(["status" => "error", "message" => "Thiếu mã hóa đơn"]);
    exit();
}

try {
    $conn = connectdb();
    error_log("PAYMENT_API: Database connected");

    // Bước 1: Kiểm tra hóa đơn tồn tại và trạng thái
    $stmt = $conn->prepare("SELECT id_hoa_don, ma_ban, trang_thai_thanh_toan FROM hoa_don WHERE id_hoa_don = ?");
    $stmt->execute([$id_hoa_don]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$order) {
        error_log("PAYMENT_API ERROR: Order not found: $id_hoa_don");
        echo json_encode(["status" => "error", "message" => "Hóa đơn không tồn tại"]);
        exit();
    }

    error_log("PAYMENT_API: Order found, payment_status=" . $order['trang_thai_thanh_toan']);

    // Bước 2: Kiểm tra đã thanh toán chưa
    if ($order['trang_thai_thanh_toan'] === 'da_thanh_toan') {
        error_log("PAYMENT_API ERROR: Order already paid");
        echo json_encode(["status" => "error", "message" => "Hóa đơn này đã được thanh toán trước đó"]);
        exit();
    }

    // Bước 3: Bắt đầu Transaction
    $conn->beginTransaction();

    // Bước 4: Cập nhật bảng hoa_don
    $stmtUpdateOrder = $conn->prepare("
        UPDATE hoa_don 
        SET trang_thai_don = 'hoan_thanh',
            trang_thai_thanh_toan = 'da_thanh_toan',
            phuong_thuc_thanh_toan = ?,
            thoi_gian_thanh_toan = NOW()
        WHERE id_hoa_don = ?
    ");
    $stmtUpdateOrder->execute([$phuong_thuc, $id_hoa_don]);

    // Bước 5: Cập nhật trạng thái bàn (nếu không phải Online)
    if ($order['ma_ban'] !== 'Online') {
        $stmtUpdateTable = $conn->prepare("UPDATE ban_an SET trang_thai = 'trong' WHERE ma_ban = ?");
        $stmtUpdateTable->execute([$order['ma_ban']]);
    }

    // Bước 6: Khấu trừ kho nguyên liệu (Dự phòng)
    // Hàm này (trong model/kho.php) đã được cấu hình CHỐNG TRỪ ĐÚP (idempotent).
    // Nếu bếp đã hoàn thành món và trừ kho rồi, hàm này sẽ tự động bỏ qua.
    // Nếu đơn hàng bỏ qua bếp và thanh toán luôn, hàm này sẽ đảm bảo nguyên liệu vẫn được trừ.
    error_log("PAYMENT_API: Calling fallback tru_kho_theo_don_hang");
    if (function_exists('tru_kho_theo_don_hang')) {
        $khoResult = tru_kho_theo_don_hang($conn, $id_hoa_don);
        error_log("PAYMENT_API: Fallback inventory update result: " . ($khoResult ? "success" : "failed"));
    }

    // Bước 7: Commit
    error_log("PAYMENT_API: Transaction active before commit: " . ($conn->inTransaction() ? "YES" : "NO"));
    if ($conn->inTransaction()) {
        $conn->commit();
        error_log("PAYMENT_API: Transaction committed successfully");
        
        // Gửi đầy đủ tín hiệu đồng bộ
        triggerFirebaseTableUpdate();    // Cho Web Admin
        triggerFirebaseKitchenUpdate();  // Cho App (Màn hình Chi tiết/Lịch sử)
        triggerFirebasePaymentUpdate($id_hoa_don); // Cho App (Màn hình QR/Thanh toán)
    } else {
        error_log("PAYMENT_API WARNING: No active transaction to commit");
    }

    echo json_encode([
        "status" => "success",
        "message" => "Thanh toán thành công và đã cập nhật kho hàng",
        "data" => [
            "id_hoa_don" => $id_hoa_don,
            "thoi_gian" => date("Y-m-d H:i:s")
        ]
    ]);

} catch (Exception $e) {
    // Nếu có lỗi thì Rollback
    error_log("PAYMENT_API ERROR: " . $e->getMessage());
    if (isset($conn) && $conn->inTransaction()) {
        $conn->rollBack();
        error_log("PAYMENT_API: Transaction rolled back");
    }
    echo json_encode([
        "status" => "error",
        "message" => "Lỗi xử lý thanh toán: " . $e->getMessage()
    ]);
}
?>
