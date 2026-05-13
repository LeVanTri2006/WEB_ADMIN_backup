<?php
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET');

// Load payment configuration
$config = require_once __DIR__ . '/../config/thanh_toan.php';
// Load database connection helper
require_once __DIR__ . '/../model/connect_db.php';

// Get invoice ID from query string
$id_hoa_don = $_GET['id_hoa_don'] ?? null;

if (!$id_hoa_don) {
    echo json_encode([
        'success' => false,
        'message' => 'Thiếu tham số id_hoa_don'
    ]);
    exit;
}

try {
    $conn = connectdb();
    $stmt = $conn->prepare('SELECT id_hoa_don, tong_tien, trang_thai_thanh_toan FROM hoa_don WHERE id_hoa_don = ?');
    $stmt->execute([$id_hoa_don]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$order) {
        echo json_encode([
            'success' => false,
            'message' => 'Hóa đơn không tồn tại'
        ]);
        exit;
    }

    // 1. Kiểm tra trạng thái thanh toán
    if ($order['trang_thai_thanh_toan'] === 'da_thanh_toan') {
        echo json_encode([
            'success' => false,
            'message' => 'Hóa đơn đã thanh toán'
        ]);
        exit;
    }

    $tong_tien = (int)$order['tong_tien'];

    // 2. Kiểm tra số tiền hợp lệ
    if ($tong_tien <= 0) {
        echo json_encode([
            'success' => false,
            'message' => 'Số tiền hóa đơn không hợp lệ'
        ]);
        exit;
    }

    // 3. Mã giao dịch nội bộ: GH + ymdHis + 4 ký tự cuối id_hoa_don
    $ma_giao_dich = 'GH' . date('ymdHis') . substr($order['id_hoa_don'], -4);

    // Nội dung chuyển khoản
    $noi_dung_chuyen_khoan = 'GH_HD_' . $order['id_hoa_don'];

    // Build SePay QR image URL
    $base_url = 'https://qr.sepay.vn/img';
    
    $query = http_build_query([
        'bank'   => $config['ma_ngan_hang_vietqr'], // SePay hỗ trợ tên/mã ngân hàng
        'acc'    => $config['so_tai_khoan'],
        'amount' => $tong_tien,
        'des'    => $noi_dung_chuyen_khoan
    ]);

    $qr_url = $base_url . '?' . $query;

    echo json_encode([
        'success' => true,
        'du_lieu' => [
            'ma_giao_dich'          => $ma_giao_dich,
            'ten_ngan_hang'         => $config['ten_ngan_hang'],
            'chu_tai_khoan'         => $config['chu_tai_khoan'],
            'so_tai_khoan'          => $config['so_tai_khoan'],
            'so_tien'               => $tong_tien,
            'noi_dung_chuyen_khoan' => $noi_dung_chuyen_khoan,
            'duong_dan_qr'          => $qr_url
        ]
    ]);
} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'message' => 'Lỗi máy chủ: ' . $e->getMessage()
    ]);
    exit;
}
?>
