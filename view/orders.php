<?php
require_once __DIR__ . '/../model/connect_db.php';
$conn = connectdb();

// Tự động hủy đơn hàng chờ thanh toán quá 10 phút
$stmtCancel = $conn->prepare("
    UPDATE hoa_don 
    SET trang_thai_don = 'huy', ghi_chu_thanh_toan = 'Hủy tự động do quá thời gian thanh toán'
    WHERE trang_thai_don = 'cho_thanh_toan' 
    AND TIMESTAMPDIFF(MINUTE, thoi_gian_tao, NOW()) >= 10
");
$stmtCancel->execute();

$pageTitle = "Quản Lý Đơn Hàng";
$activePage = "orders";

// 1. Truy vấn danh sách hóa đơn thực tế
$sql = "SELECT h.*, b.ten_ban, 
               (SELECT COUNT(*) FROM chi_tiet_hoa_don c WHERE c.id_hoa_don = h.id_hoa_don) as total_items,
               coi.dia_chi as dia_chi_giao_hang
        FROM hoa_don h
        LEFT JOIN ban_an b ON h.ma_ban = b.ma_ban
        LEFT JOIN customer_order_info coi ON h.id_hoa_don COLLATE utf8mb4_unicode_ci = coi.id_hoa_don
        ORDER BY h.thoi_gian_tao DESC";
$stmt = $conn->query($sql);
$db_orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

$orders = [];
$counts = [
    "all" => 0,
    "PENDING" => 0,
    "WAITING_PAYMENT" => 0,
    "PREPARING" => 0,
    "READY" => 0,
    "DELIVERING" => 0,
    "COMPLETED" => 0,
    "CANCELLED" => 0,
    "PAID" => 0
];

foreach ($db_orders as $row) {
    // Map trạng thái đơn hàng và thanh toán
    $status = "PENDING";
    switch ($row['trang_thai_don']) {
        case 'cho_thanh_toan': $status = "WAITING_PAYMENT"; break;
        case 'cho_bep':    $status = "PREPARING"; break;
        case 'dang_nau':   $status = "PREPARING"; break;
        case 'da_xong':    $status = "READY"; break;
        case 'hoan_thanh': $status = "COMPLETED"; break;
        case 'huy':        $status = "CANCELLED"; break;
        default:           $status = "PENDING"; break;
    }

    // Nếu đơn hàng đã xong (READY) nhưng đã thanh toán rồi, thì hiện PAID
    // Hoặc giữ nguyên READY nhưng ưu tiên nhãn "Đã thanh toán"
    if ($status === 'READY' && $row['trang_thai_thanh_toan'] === 'da_thanh_toan') {
        $status = "PAID";
    }

    $deliveryTypeStr = 'Khách Online';
    if ($row['ma_ban'] === 'Online') {
        if (!empty($row['dia_chi_giao_hang'])) {
            $addr = $row['dia_chi_giao_hang'];
            if (mb_stripos($addr, 'quán') !== false || mb_stripos($addr, 'lấy') !== false || mb_stripos($addr, 'pickup') !== false || mb_stripos($addr, 'cửa hàng') !== false || mb_stripos($addr, 'tại chỗ') !== false) {
                $deliveryTypeStr = 'Đến quán lấy';
            } else {
                $deliveryTypeStr = 'Giao tận nơi';
            }
        }
    }

    $orders[] = [
        "id"       => $row['id_hoa_don'],
        "customer" => $row['ten_ban'] ?? ($row['ma_ban'] === 'Online' ? $deliveryTypeStr : 'Bàn ' . $row['ma_ban']),
        "channel"  => ($row['ma_ban'] === 'Online' ? 'online' : 'dine-in'),
        "items"    => (int)$row['total_items'],
        "total"    => (int)$row['tong_tien'],
        "status"   => $status,
        "payment_status" => $row['trang_thai_thanh_toan'],
        "time"     => date('H:i', strtotime($row['thoi_gian_tao'])),
        "note"     => $row['ghi_chu_thanh_toan'] ?? ""
    ];

    $counts["all"]++;
    if (isset($counts[$status])) $counts[$status]++;
}

$statusMap = [
    "PENDING"         => ["bg-yellow-100 text-yellow-700",  "Chờ xác nhận", "⏳"],
    "WAITING_PAYMENT" => ["bg-orange-100 text-orange-700",  "Chờ thanh toán", "⏳"],
    "PREPARING"       => ["bg-blue-100 text-blue-700",      "Đang nấu",     "👨‍🍳"],
    "READY"           => ["bg-teal-100 text-teal-700",      "Đã nấu xong",  "🛍️"],
    "DELIVERING"      => ["bg-purple-100 text-purple-700",  "Đang giao",    "🚗"],
    "COMPLETED"       => ["bg-green-100 text-green-700",    "Hoàn thành",   "✅"],
    "PAID"            => ["bg-gray-100 text-gray-500",      "Đã thanh toán","💳"],
    "CANCELLED"       => ["bg-red-100 text-red-600",        "Đã hủy",       "❌"],
];

$channelMap = [
    "dine-in" => ["bg-orange-50 text-orange-700",  "🪑 Tại bàn"],
    "online"  => ["bg-blue-50 text-blue-700",      "🌐 Online"],
    "phone"   => ["bg-green-50 text-green-700",    "📞 Điện thoại"],
];

function fmtVND2($n) { return number_format($n, 0, '.', '.') . '₫'; }
?>
<?php include '_head.php'; ?>
<body class="bg-gray-50" x-data="{
    filterStatus: 'all',
    filterChannel: 'all',
    searchQuery: '',
    showDetail: false,
    showQR: false,
    selectedOrder: null,
    orders: [],
    async viewOrder(id) {
        this.showDetail = true;
        this.showQR = false;
        this.selectedOrder = null;
        try {
            let res = await fetch('api_get_order.php?id=' + id);
            let json = await res.json();
            if (json.status === 'success') {
                this.selectedOrder = json.data;
            } else {
                alert(json.message);
                this.showDetail = false;
            }
        } catch (e) {
            console.error(e);
            this.showDetail = false;
        }
    },
    async payOrder(id) {
        if (!confirm('Xác nhận đã thu tiền và hoàn thành đơn hàng này?')) return;
        try {
            let res = await fetch('api_checkout.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    id_hoa_don: id,
                    phuong_thuc_thanh_toan: 'tien_mat'
                })
            });
            let json = await res.json();
            if (json.status === 'success') {
                alert('Đã cập nhật thanh toán và hoàn thành đơn hàng!');
                window.location.reload();
            } else {
                alert('Lỗi: ' + json.message);
            }
        } catch (e) {
            console.error(e);
            alert('Lỗi kết nối khi thanh toán!');
        }
    },
    async completeOrder(id) {
        if (!confirm('Xác nhận đã giao cho khách và hoàn thành đơn hàng?')) return;
        try {
            let res = await fetch('api_update_order_status.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    id_hoa_don: id,
                    trang_thai_don: 'COMPLETED'
                })
            });
            let json = await res.json();
            if (json.status === 'success') {
                alert('Đã hoàn thành đơn hàng!');
                window.location.reload();
            } else {
                alert('Lỗi: ' + json.message);
            }
        } catch (e) {
            console.error(e);
            alert('Lỗi kết nối!');
        }
    }
}">

<?php include '_sidebar.php'; ?>

<main class="ml-64 min-h-screen">
    <!-- Top Bar -->
    <header class="sticky top-0 z-40 bg-white border-b border-gray-200 px-6 py-4 flex items-center justify-between">
        <div class="flex items-center gap-4">
            <button onclick="document.getElementById('sidebar').classList.toggle('open')" class="md:hidden text-gray-500 hover:text-gray-900">
                <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"/></svg>
            </button>
            <div>
                <h1 class="text-xl font-extrabold text-gray-900">📋 Quản Lý Đơn Hàng</h1>
                <p class="text-sm text-gray-500">Realtime — cập nhật lúc <?= date('H:i') ?></p>
            </div>
        </div>
        <div class="flex items-center gap-3">
            <!-- Live indicator -->
            <div class="flex items-center gap-2 bg-green-50 border border-green-200 rounded-xl px-3 py-2">
                <span class="w-2 h-2 bg-green-500 rounded-full animate-pulse"></span>
                <span class="text-xs font-semibold text-green-700">Live</span>
            </div>
            <button class="px-4 py-2 gradient-primary text-white rounded-xl text-sm font-semibold hover:opacity-90 transition">
                + Tạo Đơn Mới
            </button>
        </div>
    </header>

    <div class="p-6 space-y-6 fade-up">

        <!-- KPI Row -->
        <div class="grid grid-cols-2 md:grid-cols-4 lg:grid-cols-6 gap-4">
            <?php
            $kpiOrders = [
                ["Tất cả", "all", $counts['all'], "bg-gray-100 text-gray-700"],
                ["Chờ xác nhận", "PENDING", $counts['PENDING'], "bg-yellow-100 text-yellow-700"],
                ["Chờ thanh toán", "WAITING_PAYMENT", $counts['WAITING_PAYMENT'], "bg-orange-100 text-orange-700"],
                ["Đang nấu", "PREPARING", $counts['PREPARING'], "bg-blue-100 text-blue-700"],
                ["Đã nấu xong", "READY", $counts['READY'], "bg-teal-100 text-teal-700"],
                ["Đã thanh toán", "PAID", $counts['PAID'], "bg-gray-100 text-gray-500"],
                ["Hoàn thành", "COMPLETED", $counts['COMPLETED'], "bg-green-100 text-green-700"],
                ["Đã hủy", "CANCELLED", $counts['CANCELLED'], "bg-red-100 text-red-600"],
            ];
            foreach($kpiOrders as [$label,$key,$cnt,$cls]): ?>
            <button @click="filterStatus = '<?= $key ?>'"
                    :class="filterStatus === '<?= $key ?>' ? 'ring-2 ring-orange-400 bg-orange-50' : 'hover:shadow-md'"
                    class="bg-white rounded-2xl border border-gray-100 p-4 text-center transition-all cursor-pointer">
                <div class="text-2xl font-extrabold text-gray-900"><?= $cnt ?></div>
                <div class="text-xs font-medium text-gray-500 mt-1"><?= $label ?></div>
            </button>
            <?php endforeach; ?>
        </div>

        <!-- Filter Bar -->
        <div class="bg-white rounded-2xl border border-gray-100 p-4 flex flex-col md:flex-row gap-4 items-center">
            <div class="flex gap-2 flex-wrap">
                <?php foreach(["all"=>"Tất cả kênh","dine-in"=>"🪑 Tại bàn","online"=>"🌐 Online","phone"=>"📞 Điện thoại"] as $k=>$v): ?>
                <button @click="filterChannel='<?= $k ?>'"
                        :class="filterChannel==='<?= $k ?>' ? 'bg-orange-500 text-white' : 'bg-gray-100 text-gray-700 hover:bg-gray-200'"
                        class="px-4 py-2 rounded-xl text-sm font-medium transition-all"><?= $v ?></button>
                <?php endforeach; ?>
            </div>
            <div class="ml-auto flex items-center gap-3">
                <div class="relative">
                    <span class="absolute left-3 top-1/2 -translate-y-1/2 text-gray-400 pointer-events-none">🔍</span>
                    <input type="text" x-model="searchQuery" placeholder="Tìm mã đơn, bàn, trạng thái..."
                           class="pl-9 pr-4 py-2.5 border border-gray-300 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-orange-400 w-72 transition">
                    <button x-show="searchQuery" @click="searchQuery=''" class="absolute right-3 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600 text-lg leading-none" title="Xóa tìm kiếm">&times;</button>
                </div>
                <button class="px-4 py-2.5 border border-gray-300 rounded-xl text-sm font-medium hover:bg-gray-50 flex items-center gap-2">
                    📥 Export
                </button>
            </div>
        </div>

        <!-- Orders Table -->
        <div class="bg-white rounded-2xl border border-gray-100 overflow-hidden shadow-sm">
            <table class="w-full">
                <thead class="bg-gray-50 border-b border-gray-100">
                    <tr>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Mã Đơn</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Khách / Kênh</th>
                        <th class="px-6 py-3 text-center text-xs font-semibold text-gray-500 uppercase tracking-wider">Số Món</th>
                        <th class="px-6 py-3 text-right text-xs font-semibold text-gray-500 uppercase tracking-wider">Tổng Tiền</th>
                        <th class="px-6 py-3 text-center text-xs font-semibold text-gray-500 uppercase tracking-wider">Trạng Thái</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Ghi chú</th>
                        <th class="px-6 py-3 text-right text-xs font-semibold text-gray-500 uppercase tracking-wider">Giờ</th>
                        <th class="px-6 py-3 text-center text-xs font-semibold text-gray-500 uppercase tracking-wider">Thao Tác</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-50">
                    <?php foreach($orders as $order):
                        [$badgeClass, $statusLabel, $statusIcon] = $statusMap[$order['status']] ?? ["bg-gray-100 text-gray-600", $order['status'], ""];
                        [$chClass, $chLabel] = $channelMap[$order['channel']] ?? ["bg-gray-50 text-gray-600", $order['channel']];
                    ?>
                    <tr class="trow"
                        x-show="
                            (filterStatus  === 'all' || filterStatus  === '<?= $order['status']  ?>') &&
                            (filterChannel === 'all' || filterChannel === '<?= $order['channel'] ?>') &&
                            (searchQuery === '' || '<?= strtolower($order['id'] . ' ' . $order['customer'] . ' ' . $order['status']) ?>'.includes(searchQuery.toLowerCase()))
                        ">
                        <td class="px-6 py-4 font-bold text-gray-900 text-sm">#<?= $order['id'] ?></td>
                        <td class="px-6 py-4">
                            <p class="font-semibold text-gray-900 text-sm"><?= htmlspecialchars($order['customer']) ?></p>
                            <span class="badge <?= $chClass ?> mt-1"><?= $chLabel ?></span>
                        </td>
                        <td class="px-6 py-4 text-center text-gray-600 text-sm"><?= $order['items'] ?> món</td>
                        <td class="px-6 py-4 text-right font-bold text-gray-900 text-sm"><?= fmtVND2($order['total']) ?></td>
                        <td class="px-6 py-4 text-center">
                            <span class="badge <?= $badgeClass ?>"><?= $statusIcon ?> <?= $statusLabel ?></span>
                        </td>
                        <td class="px-6 py-4 text-sm text-gray-500 max-w-xs truncate">
                            <?= $order['note'] ? htmlspecialchars($order['note']) : '<span class="text-gray-300">—</span>' ?>
                        </td>
                        <td class="px-6 py-4 text-right text-gray-500 text-sm"><?= $order['time'] ?></td>
                        <td class="px-6 py-4 text-center">
                            <div class="flex items-center justify-center gap-1">
                                <button @click="viewOrder('<?= $order['id'] ?>')" class="px-2.5 py-1.5 bg-blue-50 text-blue-600 rounded-lg text-xs font-medium hover:bg-blue-100 transition">👁 Chi tiết</button>
                                <?php if($order['status'] === 'READY' && $order['channel'] === 'online'): ?>
                                    <button @click="payOrder('<?= $order['id'] ?>')" class="px-2.5 py-1.5 bg-orange-50 text-orange-700 rounded-lg text-xs font-bold hover:bg-orange-100 transition shadow-sm">💳 Đã thu tiền & Xong</button>
                                <?php elseif($order['status'] === 'PAID' && $order['channel'] === 'online'): ?>
                                    <button @click="completeOrder('<?= $order['id'] ?>')" class="px-2.5 py-1.5 bg-green-50 text-green-700 rounded-lg text-xs font-bold hover:bg-green-100 transition shadow-sm">✅ Đã giao & Xong</button>
                                <?php elseif(in_array($order['status'],['PENDING','PREPARING'])): ?>
                                    <button class="px-2.5 py-1.5 bg-gray-50 text-gray-400 cursor-not-allowed rounded-lg text-xs font-medium transition" title="Đang chờ bếp/nhân viên xử lý">⏳ Chờ xử lý</button>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <!-- Floor Map Quick View -->
        <div class="bg-white rounded-2xl border border-gray-100 p-6 shadow-sm">
            <div class="flex items-center justify-between mb-5">
                <h2 class="text-lg font-bold text-gray-900">🗺️ Sơ Đồ Bàn — Khu Chính</h2>
                <div class="flex gap-3 text-xs font-medium">
                    <span class="flex items-center gap-1"><span class="w-3 h-3 rounded bg-green-400 inline-block"></span>Trống</span>
                    <span class="flex items-center gap-1"><span class="w-3 h-3 rounded bg-orange-500 inline-block"></span>Đang dùng</span>
                    <span class="flex items-center gap-1"><span class="w-3 h-3 rounded bg-yellow-400 inline-block"></span>Đặt trước</span>
                    <span class="flex items-center gap-1"><span class="w-3 h-3 rounded bg-gray-300 inline-block"></span>Bảo trì</span>
                </div>
            </div>
            <div class="grid grid-cols-4 md:grid-cols-6 lg:grid-cols-8 gap-3">
                <?php
                // 2. Truy vấn danh sách bàn thực tế
                $sql_tables = "SELECT b.*, h.id_hoa_don 
                               FROM ban_an b
                               LEFT JOIN hoa_don h ON b.ma_ban = h.ma_ban 
                               AND h.trang_thai_don NOT IN ('hoan_thanh', 'huy')
                               ORDER BY b.ma_ban ASC";
                $stmt_tables = $conn->query($sql_tables);
                $db_tables = $stmt_tables->fetchAll(PDO::FETCH_ASSOC);

                $tableColors = [
                    "occupied"    => "bg-orange-500 text-white",
                    "empty"       => "bg-green-100 text-green-800 border-2 border-green-300",
                    "reserved"    => "bg-yellow-400 text-yellow-900",
                    "maintenance" => "bg-gray-200 text-gray-500",
                ];

                foreach($db_tables as $row_t): 
                    $tStatus = ($row_t['trang_thai'] === 'co_khach') ? 'occupied' : 'empty';
                    $tInfo = ($tStatus === 'occupied') ? "Đang có khách" : "Bàn trống";
                ?>
                <div class="<?= $tableColors[$tStatus] ?> rounded-xl p-3 text-center cursor-pointer hover:scale-105 transition-transform shadow-sm">
                    <div class="font-extrabold text-sm"><?= htmlspecialchars($row_t['ten_ban']) ?></div>
                    <div class="text-xs mt-1 opacity-80 truncate"><?= $tInfo ?></div>
                    <?php if($row_t['id_hoa_don']): ?>
                    <div class="text-xs mt-0.5 opacity-70">#<?= substr($row_t['id_hoa_don'], -5) ?></div>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
        </div>

    </div><!-- /p-6 -->

    <!-- Order Detail Modal -->
    <div x-show="showDetail" style="display: none;" class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50 backdrop-blur-sm" x-transition.opacity>
        <div @click.away="showDetail = false" class="bg-white rounded-2xl shadow-xl w-full max-w-lg overflow-hidden flex flex-col max-h-[90vh]" x-show="showDetail" x-transition.scale>
            <!-- Header -->
            <div class="px-6 py-4 border-b border-gray-100 flex items-center justify-between gradient-primary text-white">
                <h3 class="font-bold text-lg flex items-center gap-2">
                    <span>🧾 Chi Tiết Đơn Hàng</span>
                    <span x-text="selectedOrder ? '#' + selectedOrder.id_hoa_don : ''" class="bg-white/20 px-2 py-0.5 rounded text-sm"></span>
                </h3>
                <button @click="showDetail = false" class="text-white hover:opacity-80 transition">
                    <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                </button>
            </div>
            
            <!-- Body -->
            <div class="p-6 overflow-y-auto">
                <template x-if="!selectedOrder">
                    <div class="flex flex-col items-center justify-center py-12 gap-3">
                        <span class="animate-spin rounded-full h-8 w-8 border-b-2 border-orange-500"></span>
                        <span class="text-gray-500 text-sm">Đang tải dữ liệu...</span>
                    </div>
                </template>
                <template x-if="selectedOrder">
                    <div class="space-y-6">
                        <!-- Info -->
                        <div class="grid grid-cols-2 md:grid-cols-3 gap-4 text-sm bg-orange-50 rounded-xl p-4 border border-orange-100">
                            <div>
                                <p class="text-orange-700/70 mb-1 font-medium">Bàn / Khách</p>
                                <p class="font-extrabold text-orange-900" x-text="selectedOrder.tableName"></p>
                            </div>
                            <div>
                                <p class="text-orange-700/70 mb-1 font-medium">Tài khoản đặt</p>
                                <p class="font-extrabold text-orange-900" x-text="selectedOrder.ten_tai_khoan"></p>
                            </div>
                            <div>
                                <p class="text-orange-700/70 mb-1 font-medium">Thời gian tạo</p>
                                <p class="font-bold text-orange-900" x-text="selectedOrder.thoi_gian_tao"></p>
                            </div>
                            <div>
                                <p class="text-orange-700/70 mb-1 font-medium">Trạng thái</p>
                                <span class="px-2 py-1 bg-white text-orange-600 rounded text-xs font-bold shadow-sm" x-text="selectedOrder.trang_thai_don"></span>
                            </div>
                            <div>
                                <p class="text-orange-700/70 mb-1 font-medium">Thanh toán</p>
                                <span class="px-2 py-1 bg-white text-orange-600 rounded text-xs font-bold shadow-sm" x-text="selectedOrder.paymentStatus == 'da_thanh_toan' ? 'Đã thanh toán' : 'Chưa thanh toán'"></span>
                            </div>
                            <div>
                                <p class="text-orange-700/70 mb-1 font-medium">Tổng tiền</p>
                                <p class="font-black text-orange-600 text-lg" x-text="new Intl.NumberFormat('vi-VN', { style: 'currency', currency: 'VND' }).format(selectedOrder.tong_tien)"></p>
                            </div>
                        </div>

                        <!-- Items -->
                        <div>
                            <h4 class="font-extrabold text-gray-900 mb-4 flex items-center gap-2">
                                <span class="bg-gray-100 p-1.5 rounded-lg">🍔</span> Danh sách món ăn
                            </h4>
                            <ul class="space-y-3">
                                <template x-for="item in selectedOrder.items" :key="item.menuItemId">
                                    <li class="flex items-center justify-between bg-white p-3 rounded-xl border border-gray-100 shadow-sm hover:shadow-md transition-shadow">
                                        <div class="flex items-center gap-3">
                                            <div class="w-10 h-10 rounded-full bg-orange-100 text-orange-600 flex items-center justify-center font-black text-sm" x-text="'x' + item.qty"></div>
                                            <div>
                                                <p class="font-bold text-gray-900" x-text="item.name"></p>
                                                <template x-if="item.note">
                                                    <p class="text-xs text-orange-500 mt-0.5 bg-orange-50 inline-block px-1.5 py-0.5 rounded">📝 <span x-text="item.note"></span></p>
                                                </template>
                                            </div>
                                        </div>
                                        <div class="font-extrabold text-gray-900" x-text="new Intl.NumberFormat('vi-VN', { style: 'currency', currency: 'VND' }).format(item.price * item.qty)"></div>
                                    </li>
                                </template>
                            </ul>
                        </div>
                        <!-- QR Code Section -->
                        <template x-if="showQR">
                            <div class="mt-4 p-6 bg-white border-2 border-orange-200 rounded-xl flex flex-col items-center justify-center animate-fade-in shadow-inner">
                                <h4 class="font-extrabold text-xl mb-3 text-orange-600 flex items-center gap-2">📱 Quét Mã Thanh Toán</h4>
                                <img :src="'https://img.vietqr.io/image/TPBANK-0775109883-compact2.png?amount=' + selectedOrder.tong_tien + '&addInfo=' + selectedOrder.id_hoa_don" class="w-64 h-64 border border-gray-200 rounded-xl p-3 bg-white shadow-sm" alt="QR Code" />
                                <p class="text-sm text-gray-600 mt-4 text-center bg-gray-50 px-4 py-2 rounded-lg font-medium">Hệ thống sẽ tự động đóng popup và cập nhật trạng thái<br>ngay khi khách hàng chuyển khoản thành công!</p>
                            </div>
                        </template>
                    </div>
                </template>
            </div>
            
            <!-- Footer -->
            <div class="px-6 py-4 border-t border-gray-100 bg-gray-50 flex justify-end gap-3 w-full">
                <template x-if="selectedOrder && selectedOrder.paymentStatus !== 'da_thanh_toan'">
                    <div class="flex gap-2 mr-auto">
                        <button @click="payOrder(selectedOrder.id_hoa_don)" class="px-5 py-2.5 bg-green-500 border border-green-600 rounded-xl text-sm font-bold text-white hover:bg-green-600 transition shadow-sm flex items-center gap-2">💵 Tiền Mặt</button>
                        <button @click="showQR = true" x-show="!showQR" class="px-5 py-2.5 bg-blue-500 border border-blue-600 rounded-xl text-sm font-bold text-white hover:bg-blue-600 transition shadow-sm flex items-center gap-2">📱 Mã QR</button>
                    </div>
                </template>
                <button @click="showDetail = false" class="px-5 py-2.5 bg-white border border-gray-300 rounded-xl text-sm font-bold text-gray-700 hover:bg-gray-100 transition shadow-sm ml-auto">Đóng Lại</button>
            </div>
        </div>
    </div>
</main>

    <script type="module">
        import { initializeApp } from "https://www.gstatic.com/firebasejs/10.8.0/firebase-app.js";
        import { getFirestore, doc, onSnapshot } from "https://www.gstatic.com/firebasejs/10.8.0/firebase-firestore.js";

        const app = initializeApp({ projectId: "gourmethub-db8b2" });
        const db = getFirestore(app);

        let firstLoadT = true;
        onSnapshot(doc(db, "table_updates", "latest"), () => {
            if (firstLoadT) { firstLoadT = false; return; }
            window.location.reload();
        });

        let firstLoadK = true;
        onSnapshot(doc(db, "kitchen_updates", "latest"), () => {
            if (firstLoadK) { firstLoadK = false; return; }
            window.location.reload();
        });
    </script>
</body>
</html>
