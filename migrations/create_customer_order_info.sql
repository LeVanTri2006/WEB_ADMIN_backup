-- Create customer_order_info table
-- This table stores customer delivery information for online orders
-- Keeps hoa_don table clean for POS staff flow

CREATE TABLE IF NOT EXISTS customer_order_info (
    id INT AUTO_INCREMENT PRIMARY KEY,
    id_hoa_don VARCHAR(50) NOT NULL UNIQUE,
    ho_ten VARCHAR(100) NOT NULL,
    so_dien_thoai VARCHAR(20) NOT NULL,
    dia_chi TEXT NOT NULL,
    ghi_chu TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Index for faster lookups
CREATE INDEX idx_customer_order_info_id_hoa_don ON customer_order_info(id_hoa_don);
