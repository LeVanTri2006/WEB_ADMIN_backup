<?php
// Tắt cảnh báo lỗi để không làm hỏng JSON trả về
error_reporting(0);
ini_set('display_errors', 0);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *'); 
header('Access-Control-Allow-Methods: POST');
header('Access-Control-Allow-Headers: Content-Type');

include_once "../model/connect_db.php";

// Đọc dữ liệu JSON từ request (Android gửi lên)
$data = json_decode(file_get_contents("php://input"), true);

// Nếu không phải JSON, thử lấy từ $_POST
if (!$data) {
    $data = $_POST;
}

// Kiểm tra xem có đủ dữ liệu bắt buộc không (ít nhất phải có uid)
if (!isset($data['uid_firebase']) || empty($data['uid_firebase'])) {
    echo json_encode([
        'success' => false,
        'message' => 'Thiếu UID Firebase'
    ]);
    exit();
}

$uid_firebase = $data['uid_firebase'];
$ho_ten       = $data['ho_ten']        ?? 'Khách hàng';
$email        = $data['email']         ?? '';
$so_dien_thoai= $data['so_dien_thoai'] ?? null;

/**
 * Phân hạng thành viên theo tổng chi tiêu đã thanh toán (VNĐ):
 *   0         – <  2,000,000 : standard (Thường)
 *   2,000,000 – <  5,000,000 : silver   (Bạc)
 *   5,000,000 – < 10,000,000 : gold     (Vàng)
 *  >= 10,000,000              : platinum (Kim Cương)
 */
function tinhHangSync(int $tong): string {
    if ($tong >= 10_000_000) return 'platinum';
    if ($tong >=  5_000_000) return 'gold';
    if ($tong >=  2_000_000) return 'silver';
    return 'standard';
}

$hangLabel = ['standard' => 'Thường', 'silver' => 'Bạc', 'gold' => 'Vàng', 'platinum' => 'Kim Cương'];
$hangIcon  = ['standard' => '⭐', 'silver' => '🥈', 'gold' => '🥇', 'platinum' => '💎'];
$hangNext  = [
    'standard' => ['next' => 'silver',   'can_nang' => 2_000_000],
    'silver'   => ['next' => 'gold',     'can_nang' => 5_000_000],
    'gold'     => ['next' => 'platinum', 'can_nang' => 10_000_000],
    'platinum' => ['next' => null,       'can_nang' => null],
];

try {
    $conn = connectdb();

    // 1. Upsert thông tin khách hàng
    $sql = "INSERT INTO khach_hang (uid_firebase, ho_ten, email, so_dien_thoai, hang_thanh_vien)
            VALUES (:uid, :name, :email, :phone, 'standard')
            ON DUPLICATE KEY UPDATE
            ho_ten         = :name_update,
            email          = :email_update,
            so_dien_thoai  = COALESCE(:phone_update, so_dien_thoai)";

    $stmt = $conn->prepare($sql);
    $stmt->bindParam(':uid',          $uid_firebase);
    $stmt->bindParam(':name',         $ho_ten);
    $stmt->bindParam(':email',        $email);
    $stmt->bindParam(':phone',        $so_dien_thoai);
    $stmt->bindParam(':name_update',  $ho_ten);
    $stmt->bindParam(':email_update', $email);
    $stmt->bindParam(':phone_update', $so_dien_thoai);
    $stmt->execute();

    // 2. Tính tổng chi tiêu THỰC TẾ (chỉ hoá đơn đã thanh toán, không tính huỷ)
    $stmtSpend = $conn->prepare("
        SELECT COALESCE(SUM(tong_tien), 0) AS tong_chi_tieu
        FROM hoa_don
        WHERE ma_nguoi_dung          = :uid
          AND trang_thai_don         NOT IN ('huy', 'da_huy')
          AND trang_thai_thanh_toan  = 'da_thanh_toan'
    ");
    $stmtSpend->execute([':uid' => $uid_firebase]);
    $tongChiTieu = (int)$stmtSpend->fetchColumn();

    // 3. Tính hạng đúng và cập nhật DB
    $hangDung = tinhHangSync($tongChiTieu);
    $conn->prepare("UPDATE khach_hang SET hang_thanh_vien = :hang WHERE uid_firebase = :uid")
         ->execute([':hang' => $hangDung, ':uid' => $uid_firebase]);

    // 4. Tiền còn thiếu để lên hạng tiếp theo + % tiến trình
    $nextInfo    = $hangNext[$hangDung];
    $tienConLai  = $nextInfo['can_nang'] ? max(0, $nextInfo['can_nang'] - $tongChiTieu) : 0;
    $phanTram    = $nextInfo['can_nang']
        ? min(100, round(($tongChiTieu / $nextInfo['can_nang']) * 100))
        : 100;

    echo json_encode([
        'success' => true,
        'message' => 'Đồng bộ khách hàng thành công',
        'hang_thanh_vien' => [
            'ma_hang'        => $hangDung,
            'ten_hang'       => $hangLabel[$hangDung],
            'icon'           => $hangIcon[$hangDung],
            'tong_chi_tieu'  => $tongChiTieu,
            'hang_tiep_theo' => $nextInfo['next'] ? $hangLabel[$nextInfo['next']] : null,
            'tien_can_them'  => $tienConLai,
            'phan_tram'      => $phanTram,
        ]
    ]);

} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'message' => 'Lỗi đồng bộ: ' . $e->getMessage()
    ]);
}
exit();
?>
