<?php
error_reporting(0);
ini_set('display_errors', 0);

header('Content-Type: application/json; charset=utf-8');

include_once "../model/connect_db.php";

try {
    $conn = connectdb();
    
    $sql = "SELECT 
                mon_an.ma_mon_an, 
                mon_an.ten_mon, 
                mon_an.gia_ban, 
                mon_an.ma_danh_muc, 
                danh_muc.ten_danh_muc, 
                mon_an.duong_dan_anh, 
                mon_an.mo_ta_ngan, 
                mon_an.trang_thai,
                COALESCE((SELECT SUM(so_luong) FROM chi_tiet_hoa_don WHERE ma_mon_an = mon_an.ma_mon_an), 0) as da_ban
            FROM mon_an 
            LEFT JOIN danh_muc ON mon_an.ma_danh_muc = danh_muc.id"; 
            
    $stmt = $conn->prepare($sql);
    $stmt->execute();
    $result = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Trong api_menu.php, trước khi echo json_encode($result);
foreach ($result as &$item) {
    $item['gia_ban'] = (int)$item['gia_ban'];
    // Giữ nguyên trang_thai là chuỗi (dang_ban/tam_dung) để app dễ xử lý
    
    // Thêm dòng này để nối link ảnh động theo tên miền hiện tại (ngrok, localhost, v.v)
    if (!empty($item['duong_dan_anh'])) {
        // Ưu tiên kiểm tra HTTP_X_FORWARDED_PROTO do ngrok sử dụng
        $protocol = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') || 
                    (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https') 
                    ? "https" : "http";
        $host = $_SERVER['HTTP_HOST']; // tự động lấy tên miền ngrok hoặc IP
        $item['duong_dan_anh'] = $protocol . "://" . $host . "/WEB_ADMIN-main/view/" . $item['duong_dan_anh'];
    }
}

    echo json_encode($result);
} catch (Exception $e) {
    echo json_encode([]);
}
exit();
?>