<?php
header('Content-Type: application/json; charset=utf-8');
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET");
header("Access-Control-Allow-Headers: Content-Type");

include_once "../model/connect_db.php";

error_log("KITCHEN_API: api_get_kitchen_orders.php called");

try {
    $conn = connectdb();
    error_log("KITCHEN_API: Database connected successfully");
    
    // Lấy đơn hàng đang chờ/đang nấu
    $sql = "
        SELECT 
            h.id_hoa_don, 
            b.ten_ban, 
            h.trang_thai_don, 
            h.thoi_gian_tao,
            h.ma_ban
        FROM hoa_don h
        LEFT JOIN ban_an b ON h.ma_ban = b.ma_ban
        WHERE h.trang_thai_don IN ('cho_bep', 'dang_nau')
        ORDER BY h.thoi_gian_tao ASC
    ";
    
    error_log("KITCHEN_API: Query: " . $sql);
    
    $stmt = $conn->prepare($sql);
    $stmt->execute();
    $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    error_log("KITCHEN_API: Found " . count($orders) . " orders");
    
    $kitchenOrders = [];
    
    foreach ($orders as $order) {
        // Lấy chi tiết món
        $sqlDetail = "
            SELECT 
                c.ma_mon_an, 
                m.ten_mon, 
                c.so_luong, 
                c.gia_ban, 
                c.ghi_chu
            FROM chi_tiet_hoa_don c
            LEFT JOIN mon_an m ON c.ma_mon_an = m.ma_mon_an
            WHERE c.id_hoa_don = ?
        ";
        
        $stmtDetail = $conn->prepare($sqlDetail);
        $stmtDetail->execute([$order['id_hoa_don']]);
        $items = $stmtDetail->fetchAll(PDO::FETCH_ASSOC);
        
        error_log("KITCHEN_API: Order " . $order['id_hoa_don'] . " has " . count($items) . " items");
        
        // Map trạng thái DB sang Android
        $statusMap = [
            'cho_bep' => 'PENDING',
            'dang_nau' => 'PREPARING'
        ];
        
        $androidStatus = $statusMap[$order['trang_thai_don']] ?? 'PENDING';
        
        // Tính toán quy định thời gian theo yêu cầu:
        // Món chính/khai vị/tráng miệng/nước: mặc định 10 phút.
        // Từ 5 cái trở lên cứ cộng thêm 10 phút. (1-4: 10p, 5-9: 20p, 10-14: 30p)
        $targetTimeMinutes = 0;
        $orderItems = [];
        foreach ($items as $item) {
            $qty = (int)$item['so_luong'];
            $itemTime = 10 + floor($qty / 5) * 10;
            $targetTimeMinutes += $itemTime;
            
            $orderItems[] = [
                "menuItemId" => $item['ma_mon_an'],
                "name" => $item['ten_mon'],
                "qty" => $qty,
                "price" => (int)$item['gia_ban'],
                "note" => $item['ghi_chu'] ?? ""
            ];
        }
        
        $createdAt = strtotime($order['thoi_gian_tao']) * 1000; // ms
        
        $kitchenOrders[] = [
            "orderId" => $order['id_hoa_don'],
            "tableName" => $order['ten_ban'] ?? 'Online',
            "status" => $androidStatus,
            "createdAt" => $createdAt,
            "targetTimeMinutes" => $targetTimeMinutes,
            "items" => $orderItems
        ];
    }
    
    error_log("KITCHEN_API: Returning " . count($kitchenOrders) . " kitchen orders");
    
    echo json_encode([
        "status" => "success",
        "data" => $kitchenOrders
    ], JSON_UNESCAPED_UNICODE);
    
} catch (Exception $e) {
    error_log("KITCHEN_API ERROR: " . $e->getMessage());
    echo json_encode([
        "status" => "error",
        "message" => $e->getMessage()
    ], JSON_UNESCAPED_UNICODE);
}
?>
