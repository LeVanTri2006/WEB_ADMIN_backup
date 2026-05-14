<?php
date_default_timezone_set('Asia/Ho_Chi_Minh');

// ==== CẤU HÌNH SEPAY ====
define('SEPAY_API_KEY', 'SP-LIVE-LV2B963A');
define('SEPAY_SECRET_KEY', 'spsk_live_t5kau2ENLLSkPBAEcbU13f5dEdvk9SpN');
// Thay ten-mien-cua-ban.com bằng tên miền thật của bạn
//define('BASE_URL_WEB', 'https://ten-mien-cua-ban.com/'); 



function connectdb(){
    static $conn = null;
    $servername = "localhost";
    $username = "h4546889fc_nguyen2006";
    $password = "Nguyen12345@";
    //$port = 3306; // Đảm bảo port này đúng với XAMPP của bạn (thử đổi sang 3306 nếu vẫn lỗi)

    if($conn === null){
        try {
            $conn = new PDO(
                "mysql:host=$servername;port=$port;dbname=h4546889fc_web_admin_test;charset=utf8mb4",
                $username,
                $password
            );
            $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        } catch(PDOException $e) {
            // KHÔNG dùng die ở đây, để file menu.php xử lý lỗi
            return null;
        }
    }
    return $conn;
}

// Hàm gửi trigger cập nhật bàn lên Firebase
function triggerFirebaseTableUpdate() {
    $url = 'https://firestore.googleapis.com/v1/projects/gourmethub-db8b2/databases/(default)/documents/table_updates/latest';
    $data = [
        'fields' => [
            'timestamp' => [
                'stringValue' => (string)(microtime(true) * 1000)
            ]
        ]
    ];
    $options = [
        'http' => [
            'header'  => "Content-type: application/json\r\n",
            'method'  => 'PATCH',
            'content' => json_encode($data)
        ]
    ];
    $context  = stream_context_create($options);
    @file_get_contents($url, false, $context);
}

// Hàm gửi trigger cập nhật thanh toán lên Firebase
function triggerFirebasePaymentUpdate($orderId) {
    if (empty($orderId)) return;
    
    // Tạo document trong collection PaymentStatus với ID = orderId
    $url = 'https://firestore.googleapis.com/v1/projects/gourmethub-db8b2/databases/(default)/documents/PaymentStatus/' . $orderId;
    $data = [
        'fields' => [
            'status' => [
                'stringValue' => 'da_thanh_toan'
            ],
            'timestamp' => [
                'stringValue' => (string)(microtime(true) * 1000)
            ]
        ]
    ];
    $options = [
        'http' => [
            'header'  => "Content-type: application/json\r\n",
            'method'  => 'PATCH', // Dùng PATCH để tạo hoặc cập nhật document
            'content' => json_encode($data)
        ]
    ];
    $context  = stream_context_create($options);
    @file_get_contents($url, false, $context);
}

// Hàm gửi trigger cập nhật Kitchen lên Firebase
function triggerFirebaseKitchenUpdate() {
    $url = 'https://firestore.googleapis.com/v1/projects/gourmethub-db8b2/databases/(default)/documents/kitchen_updates/latest';
    $data = [
        'fields' => [
            'timestamp' => [
                'stringValue' => (string)(microtime(true) * 1000)
            ]
        ]
    ];
    $options = [
        'http' => [
            'header'  => "Content-type: application/json\r\n",
            'method'  => 'PATCH',
            'content' => json_encode($data)
        ]
    ];
    $context  = stream_context_create($options);
    @file_get_contents($url, false, $context);
}
?>