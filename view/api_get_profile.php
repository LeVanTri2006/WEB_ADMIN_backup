<?php
/**
 * api_get_profile.php
 * Android gọi: GET api_get_profile.php?uid=<uid_firebase>
 * Trả về thông tin hạng thành viên và tiến trình lên hạng.
 */

error_reporting(0);
ini_set('display_errors', 0);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET');
header('Access-Control-Allow-Headers: Content-Type');

include_once "../model/connect_db.php";

$uid = trim($_GET['uid'] ?? '');

if (empty($uid)) {
    echo json_encode(['success' => false, 'message' => 'Thiếu tham số uid']);
    exit();
}

/**
 * Phân hạng theo tổng chi tiêu đã thanh toán (VNĐ):
 *   0         – <  2,000,000 : standard (Thường)
 *   2,000,000 – <  5,000,000 : silver   (Bạc)
 *   5,000,000 – < 10,000,000 : gold     (Vàng)
 *  >= 10,000,000              : platinum (Kim Cương)
 */
function tinhHangProfile(int $tong): string {
    if ($tong >= 10_000_000) return 'platinum';
    if ($tong >=  5_000_000) return 'gold';
    if ($tong >=  2_000_000) return 'silver';
    return 'standard';
}

$hangLabel = ['standard' => 'Thường', 'silver' => 'Bạc', 'gold' => 'Vàng', 'platinum' => 'Kim Cương'];
$hangIcon  = ['standard' => '⭐',     'silver' => '🥈',  'gold' => '🥇',   'platinum' => '💎'];
$hangNext  = [
    'standard' => ['next' => 'silver',   'can_nang' => 2_000_000],
    'silver'   => ['next' => 'gold',     'can_nang' => 5_000_000],
    'gold'     => ['next' => 'platinum', 'can_nang' => 10_000_000],
    'platinum' => ['next' => null,       'can_nang' => null],
];

try {
    $conn = connectdb();
    if (!$conn) throw new Exception('Không thể kết nối CSDL');

    // Lấy thông tin khách hàng
    $stmtUser = $conn->prepare(
        "SELECT uid_firebase, ho_ten, email, so_dien_thoai, hang_thanh_vien, ngay_dang_ky
         FROM khach_hang WHERE uid_firebase = :uid LIMIT 1"
    );
    $stmtUser->execute([':uid' => $uid]);
    $user = $stmtUser->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        echo json_encode(['success' => false, 'message' => 'Không tìm thấy tài khoản']);
        exit();
    }

    // Tính tổng chi tiêu thực tế (đã thanh toán, không bị huỷ)
    $stmtSpend = $conn->prepare("
        SELECT
            COALESCE(SUM(tong_tien), 0)  AS tong_chi_tieu,
            COUNT(id_hoa_don)            AS so_don_hang
        FROM hoa_don
        WHERE ma_nguoi_dung         = :uid
          AND trang_thai_don        NOT IN ('huy', 'da_huy')
          AND trang_thai_thanh_toan = 'da_thanh_toan'
    ");
    $stmtSpend->execute([':uid' => $uid]);
    $spend = $stmtSpend->fetch(PDO::FETCH_ASSOC);

    $tongChiTieu = (int)$spend['tong_chi_tieu'];
    $soDonHang   = (int)$spend['so_don_hang'];

    // Cập nhật hạng đúng vào DB nếu cần
    $hangDung = tinhHangProfile($tongChiTieu);
    if ($user['hang_thanh_vien'] !== $hangDung) {
        $conn->prepare("UPDATE khach_hang SET hang_thanh_vien = :hang WHERE uid_firebase = :uid")
             ->execute([':hang' => $hangDung, ':uid' => $uid]);
    }

    // Tính tiến trình lên hạng tiếp theo
    $nextInfo   = $hangNext[$hangDung];
    $tienConLai = $nextInfo['can_nang'] ? max(0, $nextInfo['can_nang'] - $tongChiTieu) : 0;
    $phanTram   = $nextInfo['can_nang']
        ? min(100, round(($tongChiTieu / $nextInfo['can_nang']) * 100))
        : 100;

    echo json_encode([
        'success' => true,
        'data'    => [
            'uid_firebase'   => $user['uid_firebase'],
            'ho_ten'         => $user['ho_ten'],
            'email'          => $user['email'],
            'so_dien_thoai'  => $user['so_dien_thoai'],
            'ngay_dang_ky'   => $user['ngay_dang_ky'],
            'so_don_hang'    => $soDonHang,
            'hang_thanh_vien'=> [
                'ma_hang'        => $hangDung,
                'ten_hang'       => $hangLabel[$hangDung],
                'icon'           => $hangIcon[$hangDung],
                'tong_chi_tieu'  => $tongChiTieu,
                'hang_tiep_theo' => $nextInfo['next'] ? $hangLabel[$nextInfo['next']] : null,
                'tien_can_them'  => $tienConLai,
                'phan_tram'      => $phanTram,   // 0–100 dùng cho ProgressBar
            ],
        ]
    ]);

} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => 'Lỗi: ' . $e->getMessage()]);
}
exit();
?>
