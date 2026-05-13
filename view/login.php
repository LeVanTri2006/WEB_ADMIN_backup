<?php
session_start();
include "../model/connect_db.php";

$error = "";

if (isset($_POST['login'])) {
    $email = $_POST['email'];
    $password = md5($_POST['password']); // Using MD5 as per the SQL dump pattern

    $conn = connectdb();
    $stmt = $conn->prepare("SELECT * FROM nhan_vien WHERE email = ? AND mat_khau = ? AND trang_thai = 'active'");
    $stmt->execute([$email, $password]);
    $user = $stmt->fetch();

    if ($user) {
        if ($user['vai_tro'] === 'admin') {
            $_SESSION['user_id'] = $user['ma_nhan_vien'];
            $_SESSION['user_name'] = $user['ho_ten'];
            $_SESSION['user_role'] = $user['vai_tro'];
            header("Location: index.php");
            exit();
        } else {
            $error = "Tài khoản của bạn không có quyền truy cập trang quản trị.";
        }
    } else {
        $error = "Email hoặc mật khẩu không chính xác.";
    }
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Đăng nhập | Gourmet Hub Admin</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        body { font-family: 'Plus Jakarta Sans', sans-serif; }
        .gradient-bg {
            background: linear-gradient(135deg, #FF6F00 0%, #E65100 100%);
        }
        .glass-card {
            background: rgba(255, 255, 255, 0.95);
            backdrop-filter: blur(10px);
            border: 1px solid rgba(255, 255, 255, 0.2);
        }
    </style>
</head>
<body class="bg-gray-50 flex items-center justify-center min-h-screen p-4">

    <div class="max-w-md w-full">
        <!-- Logo Section -->
        <div class="text-center mb-8">
            <div class="inline-flex items-center justify-center w-16 h-16 rounded-2xl gradient-bg shadow-lg mb-4">
                <span class="text-3xl">🍳</span>
            </div>
            <h1 class="text-2xl font-extrabold text-gray-900">Gourmet Hub</h1>
            <p class="text-gray-500">Hệ thống quản trị nhà hàng thông minh</p>
        </div>

        <!-- Login Card -->
        <div class="glass-card rounded-3xl shadow-2xl p-8">
            <h2 class="text-xl font-bold text-gray-800 mb-6 text-center">Đăng Nhập Quản Trị</h2>

            <?php if ($error): ?>
                <div class="bg-red-50 border border-red-200 text-red-600 px-4 py-3 rounded-xl text-sm mb-6 flex items-center gap-3">
                    <span>⚠️</span>
                    <?= $error ?>
                </div>
            <?php endif; ?>

            <form action="login.php" method="POST" class="space-y-5">
                <div>
                    <label class="block text-sm font-semibold text-gray-700 mb-1.5">Email truy cập</label>
                    <input type="email" name="email" required
                        class="w-full px-4 py-3 rounded-xl border border-gray-200 focus:ring-2 focus:ring-orange-500 focus:border-orange-500 transition outline-none"
                        placeholder="admin@gourmethub.vn">
                </div>

                <div>
                    <div class="flex items-center justify-between mb-1.5">
                        <label class="block text-sm font-semibold text-gray-700">Mật khẩu</label>
                        <a href="#" class="text-xs font-semibold text-orange-600 hover:underline">Quên mật khẩu?</a>
                    </div>
                    <input type="password" name="password" required
                        class="w-full px-4 py-3 rounded-xl border border-gray-200 focus:ring-2 focus:ring-orange-500 focus:border-orange-500 transition outline-none"
                        placeholder="••••••••">
                </div>

                <div class="flex items-center gap-2 py-2">
                    <input type="checkbox" id="remember" class="w-4 h-4 text-orange-600 rounded border-gray-300 focus:ring-orange-500">
                    <label for="remember" class="text-sm text-gray-600">Ghi nhớ đăng nhập</label>
                </div>

                <button type="submit" name="login"
                    class="w-full py-3.5 rounded-xl gradient-bg text-white font-bold shadow-lg shadow-orange-200 hover:opacity-90 active:scale-[0.98] transition">
                    Đăng Nhập Ngay
                </button>
            </form>
        </div>

        <p class="text-center mt-8 text-sm text-gray-500">
            &copy; 2026 Gourmet Hub System. Powered by Antigravity.
        </p>
    </div>

</body>
</html>
