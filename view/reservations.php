<?php
require_once __DIR__ . '/../model/connect_db.php';
$conn = connectdb();

try {
    $conn->exec("ALTER TABLE dat_ban ADD COLUMN ngay_tao TIMESTAMP DEFAULT CURRENT_TIMESTAMP");
} catch (Exception $e) {}

// Tự động hủy đặt bàn chờ thanh toán quá 10 phút
try {
    $stmtCancel = $conn->prepare("
        UPDATE dat_ban 
        SET trang_thai = 'CANCELLED'
        WHERE trang_thai = 'WAITING_PAYMENT' 
        AND TIMESTAMPDIFF(MINUTE, ngay_tao, NOW()) >= 10
    ");
    $stmtCancel->execute();
} catch (Exception $e) {}

$pageTitle = "Lịch Đặt Bàn";
$activePage = "reservations";

// Xử lý cập nhật trạng thái
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] == 'update_status') {
    $id = $_POST['ma_dat_cho'];
    $newStatus = $_POST['trang_thai'];
    $stmt = $conn->prepare("UPDATE dat_ban SET trang_thai = ? WHERE ma_dat_cho = ?");
    $stmt->execute([$newStatus, $id]);
    triggerFirebasePaymentUpdate($id); // Báo cho màn hình QR (nếu khách đang mở)
    triggerFirebaseTableUpdate(); // Trigger global update cho Web
    triggerFirebaseKitchenUpdate(); // Trigger global update cho App (Lịch sử đặt bàn)
    header("Location: index.php?act=reservations");
    exit;
}

// Lấy danh sách lịch đặt bàn
$sql = "SELECT * FROM dat_ban ORDER BY thoi_gian DESC";
$stmt = $conn->query($sql);
$db_reservations = $stmt->fetchAll(PDO::FETCH_ASSOC);

$reservations = [];
$counts = [
    "all" => 0,
    "WAITING_PAYMENT" => 0,
    "CONFIRMED" => 0,
    "DA_XEP_BAN" => 0,
    "COMPLETED" => 0,
    "CANCELLED" => 0
];

foreach ($db_reservations as $row) {
    $status = $row['trang_thai'] ?: 'WAITING_PAYMENT';
    if ($status === 'PENDING') $status = 'WAITING_PAYMENT';
    
    $reservations[] = [
        "id"       => $row['ma_dat_cho'],
        "customer" => $row['ho_ten'],
        "phone"    => $row['so_dien_thoai'],
        "datetime" => $row['thoi_gian'],
        "pax"      => (int)$row['so_nguoi'],
        "zone"     => $row['khu_vuc'],
        "note"     => $row['ghi_chu'],
        "deposit"  => (int)$row['tien_dat_coc'],
        "status"   => $status,
    ];

    $counts["all"]++;
    if (isset($counts[$status])) $counts[$status]++;
    else $counts[$status] = 1;
}

$statusMap = [
    "WAITING_PAYMENT" => ["bg-orange-100 text-orange-700",  "Chờ thanh toán", "⏳"],
    "CONFIRMED" => ["bg-blue-100 text-blue-700",      "Đã Cọc",  "✅"],
    "DA_XEP_BAN"=> ["bg-purple-100 text-purple-700",  "Đã Nhận Bàn", "🪑"],
    "COMPLETED" => ["bg-green-100 text-green-700",    "Hoàn Thành", "🎉"],
    "CANCELLED" => ["bg-red-100 text-red-700",        "Đã Hủy", "❌"]
];
?>

<!DOCTYPE html>
<html lang="vi">
<head>
    <?php include '_head.php'; ?>
    <!-- Thêm QRCode.js (tùy chọn nếu cần sinh QR tại Admin, nhưng khách đã có QR trên app) -->
</head>

<body class="bg-gray-50 text-gray-800" x-data="reservationsApp()">
    
    <?php include '_sidebar.php'; ?>

    <main class="ml-64 p-8">
        <!-- Header -->
        <div class="flex justify-between items-center mb-8">
            <div>
                <h1 class="text-3xl font-extrabold text-gray-900 tracking-tight">Lịch Đặt Bàn</h1>
                <p class="text-gray-500 mt-1">Quản lý các lượt đặt chỗ và nhận bàn của khách hàng</p>
            </div>
            <div class="flex gap-3">
                <div class="relative">
                    <span class="absolute inset-y-0 left-0 flex items-center pl-3 text-gray-400">🔍</span>
                    <input type="text" x-model="searchQuery" placeholder="Tìm theo tên, SĐT, mã..." 
                           class="pl-10 pr-4 py-2 border border-gray-200 rounded-xl focus:ring-2 focus:ring-primary/20 focus:border-primary outline-none shadow-sm w-64 transition-all">
                </div>
            </div>
        </div>

        <!-- Filter Tabs -->
        <div class="flex gap-2 overflow-x-auto pb-4 mb-6 scrollbar-hide">
            <button @click="currentFilter = 'all'" 
                    class="px-5 py-2 rounded-xl font-medium text-sm transition-all flex items-center gap-2 whitespace-nowrap"
                    :class="currentFilter === 'all' ? 'bg-gray-900 text-white shadow-md' : 'bg-white text-gray-600 hover:bg-gray-50 border border-gray-200'">
                Tất cả <span class="bg-white/20 px-2 py-0.5 rounded-full text-xs"><?= $counts['all'] ?></span>
            </button>
            <?php foreach($statusMap as $key => $meta): ?>
                <?php if (isset($counts[$key])): ?>
                <button @click="currentFilter = '<?= $key ?>'" 
                        class="px-5 py-2 rounded-xl font-medium text-sm transition-all flex items-center gap-2 whitespace-nowrap"
                        :class="currentFilter === '<?= $key ?>' ? '<?= str_replace(['text-', 'bg-'], ['bg-', 'text-white border-'], explode(' ', $meta[0])[1]) ?> bg-opacity-90 shadow-md border-transparent' : 'bg-white text-gray-600 hover:bg-gray-50 border border-gray-200'">
                    <?= $meta[2] ?> <?= $meta[1] ?> 
                    <span class="bg-gray-100 text-gray-600 px-2 py-0.5 rounded-full text-xs"
                          :class="currentFilter === '<?= $key ?>' ? 'bg-white/20 text-white' : ''"><?= $counts[$key] ?></span>
                </button>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>

        <!-- Reservations List -->
        <div class="space-y-4">
            <template x-for="res in filteredReservations()" :key="res.id">
                <div class="bg-white p-5 rounded-2xl shadow-sm border border-gray-100 flex items-center gap-6 hover:shadow-md transition-shadow">
                    
                    <!-- Icon Status -->
                    <div class="w-14 h-14 rounded-2xl flex items-center justify-center flex-shrink-0 text-2xl"
                         :class="statusStyles[res.status]?.[0] || 'bg-gray-100'">
                        <span x-text="statusStyles[res.status]?.[2] || '📝'"></span>
                    </div>

                    <!-- Main Info -->
                    <div class="flex-1 min-w-0">
                        <div class="flex items-center gap-3 mb-1">
                            <span class="font-bold text-lg text-gray-900 truncate" x-text="res.customer"></span>
                            <span class="text-sm font-semibold bg-gray-100 text-gray-600 px-2.5 py-0.5 rounded-lg border border-gray-200" x-text="res.phone"></span>
                            <span class="px-2.5 py-0.5 rounded-lg text-xs font-bold uppercase tracking-wide"
                                  :class="statusStyles[res.status]?.[0] || 'bg-gray-100'"
                                  x-text="statusStyles[res.status]?.[1] || res.status"></span>
                        </div>
                        <div class="flex flex-wrap items-center gap-4 text-sm text-gray-500 mt-2">
                            <div class="flex items-center gap-1.5"><span class="text-gray-400">🆔</span> <span x-text="res.id"></span></div>
                            <div class="flex items-center gap-1.5"><span class="text-gray-400">📅</span> <span x-text="res.datetime"></span></div>
                            <div class="flex items-center gap-1.5"><span class="text-gray-400">👥</span> <span x-text="res.pax + ' người'"></span></div>
                            <div class="flex items-center gap-1.5"><span class="text-gray-400">📍</span> <span x-text="res.zone"></span></div>
                        </div>
                        <template x-if="res.note">
                            <div class="mt-2 text-sm text-orange-600 bg-orange-50 px-3 py-1.5 rounded-lg border border-orange-100 inline-block">
                                <span class="font-medium">Ghi chú:</span> <span x-text="res.note"></span>
                            </div>
                        </template>
                    </div>

                    <!-- Right Info & Actions -->
                    <div class="flex flex-col items-end gap-3 flex-shrink-0">
                        <div class="text-right">
                            <div class="text-sm text-gray-500 mb-0.5">Tiền cọc</div>
                            <div class="font-bold text-gray-900" x-text="formatCurrency(res.deposit)"></div>
                        </div>

                        <div class="flex gap-2">
                            <!-- Hành động tùy theo trạng thái -->
                            <template x-if="res.status === 'WAITING_PAYMENT'">
                                <form method="POST" class="inline">
                                    <input type="hidden" name="action" value="update_status">
                                    <input type="hidden" name="ma_dat_cho" :value="res.id">
                                    <input type="hidden" name="trang_thai" value="CONFIRMED">
                                    <button type="submit" class="px-4 py-2 bg-blue-50 text-blue-700 hover:bg-blue-100 rounded-xl font-semibold text-sm transition-colors border border-blue-200">
                                        Xác nhận đã cọc
                                    </button>
                                </form>
                            </template>

                            <template x-if="res.status === 'CONFIRMED'">
                                <form method="POST" class="inline">
                                    <input type="hidden" name="action" value="update_status">
                                    <input type="hidden" name="ma_dat_cho" :value="res.id">
                                    <input type="hidden" name="trang_thai" value="DA_XEP_BAN">
                                    <button type="submit" class="px-4 py-2 bg-purple-50 text-purple-700 hover:bg-purple-100 rounded-xl font-semibold text-sm transition-colors border border-purple-200">
                                        Đã nhận bàn (Check-in)
                                    </button>
                                </form>
                            </template>
                            
                            <template x-if="res.status === 'DA_XEP_BAN'">
                                <form method="POST" class="inline">
                                    <input type="hidden" name="action" value="update_status">
                                    <input type="hidden" name="ma_dat_cho" :value="res.id">
                                    <input type="hidden" name="trang_thai" value="COMPLETED">
                                    <button type="submit" class="px-4 py-2 bg-green-50 text-green-700 hover:bg-green-100 rounded-xl font-semibold text-sm transition-colors border border-green-200">
                                        Hoàn Thành
                                    </button>
                                </form>
                            </template>

                            <template x-if="res.status === 'WAITING_PAYMENT' || res.status === 'CONFIRMED'">
                                <form method="POST" class="inline" onsubmit="return confirm('Bạn có chắc chắn muốn hủy đặt bàn này không?');">
                                    <input type="hidden" name="action" value="update_status">
                                    <input type="hidden" name="ma_dat_cho" :value="res.id">
                                    <input type="hidden" name="trang_thai" value="CANCELLED">
                                    <button type="submit" class="px-3 py-2 bg-red-50 text-red-600 hover:bg-red-100 rounded-xl font-semibold text-sm transition-colors border border-red-200" title="Hủy bàn">
                                        ❌
                                    </button>
                                </form>
                            </template>
                        </div>
                    </div>
                </div>
            </template>
            
            <!-- Empty State -->
            <div x-show="filteredReservations().length === 0" style="display: none;" class="bg-white p-12 rounded-2xl border border-dashed border-gray-300 text-center">
                <div class="text-4xl mb-3 opacity-50">🪑</div>
                <h3 class="text-lg font-bold text-gray-900 mb-1">Không tìm thấy lịch đặt bàn</h3>
                <p class="text-gray-500">Chưa có lịch đặt bàn nào phù hợp với bộ lọc hiện tại.</p>
            </div>
        </div>
    </main>

    <script>
    function reservationsApp() {
        return {
            reservations: <?= json_encode($reservations) ?>,
            statusStyles: <?= json_encode($statusMap) ?>,
            currentFilter: 'all',
            searchQuery: '',

            filteredReservations() {
                return this.reservations.filter(res => {
                    const matchFilter = this.currentFilter === 'all' || res.status === this.currentFilter;
                    const q = this.searchQuery.toLowerCase();
                    const matchSearch = q === '' || 
                                        res.id.toLowerCase().includes(q) || 
                                        res.customer.toLowerCase().includes(q) ||
                                        res.phone.includes(q);
                    return matchFilter && matchSearch;
                });
            },

            formatCurrency(val) {
                return new Intl.NumberFormat('vi-VN', { style: 'currency', currency: 'VND' }).format(val);
            }
        }
    }
    </script>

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
    </script>
</body>
</html>
