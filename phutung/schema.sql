-- Bảng dữ liệu bảng kê phụ tùng (độc lập với bangke_items và EMS-LSS).
-- Tự tạo khi mở phutung.php; file này chỉ để tham chiếu.

CREATE TABLE IF NOT EXISTS phutung_items (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  stt INT NOT NULL DEFAULT 0,
  request_date DATE NOT NULL,
  route_leg VARCHAR(255) NOT NULL DEFAULT '',
  flight_no VARCHAR(100) NOT NULL DEFAULT '',
  airway_bill VARCHAR(120) NOT NULL DEFAULT '',
  vin_no VARCHAR(120) NOT NULL DEFAULT '',
  serial_no VARCHAR(120) NOT NULL DEFAULT '',
  do_codes TEXT NOT NULL,
  waybill_nos TEXT NOT NULL,
  package_count INT NOT NULL DEFAULT 0,
  weight DECIMAL(12,2) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_request_date (request_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
