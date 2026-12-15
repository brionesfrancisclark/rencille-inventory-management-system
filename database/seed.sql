-- RENCILLE IMS — starting data (D9). No phone brands, models or compatibility.

INSERT INTO categories (id, name, code, detail_type, description, sort_order) VALUES
  (1, 'Cellphone Replacement Parts',    'CP',   'phone_compatibility', 'Replacement parts for cellphones', 1),
  (2, 'Computer Parts and Hardware',    'PC',   'specifications',      'Computer components, peripherals and accessories', 2),
  (3, 'CCTV Equipment and Accessories', 'CCTV', 'specifications',      'CCTV cameras, recorders and accessories', 3),
  (4, 'Piso WiFi Components',           'PW',   'specifications',      'Piso WiFi machines, network and power parts', 4);

INSERT INTO subcategories (category_id, name, sort_order) VALUES
  (1, 'LCD / Display', 1), (1, 'Battery', 2), (1, 'Charging Flex', 3), (1, 'Charging Board', 4),
  (1, 'Camera', 5), (1, 'Speaker', 6), (1, 'Microphone', 7), (1, 'Back Cover', 8),
  (1, 'Power and Volume Flex', 9), (1, 'Other Cellphone Parts', 10),
  (2, 'Processor / CPU', 1), (2, 'Motherboard', 2), (2, 'RAM', 3), (2, 'SSD / HDD', 4),
  (2, 'Graphics Card', 5), (2, 'Power Supply', 6), (2, 'Computer Fans', 7), (2, 'Computer Casing', 8),
  (2, 'Monitors', 9), (2, 'Keyboards and Mouse', 10), (2, 'Other Computer Accessories', 11),
  (3, 'CCTV Cameras', 1), (3, 'DVR / NVR', 2), (3, 'Hard Drives', 3), (3, 'Power Supplies', 4),
  (3, 'Cables', 5), (3, 'Connectors', 6), (3, 'Adapters', 7), (3, 'Other CCTV Accessories', 8),
  (4, 'WiFi Routers', 1), (4, 'Access Points', 2), (4, 'Coin Acceptors', 3), (4, 'WiFi Boards', 4),
  (4, 'Power Adapters', 5), (4, 'LAN Cables', 6), (4, 'Network Switches', 7),
  (4, 'Other Piso WiFi Components', 8);

INSERT INTO system_settings (setting_key, setting_value) VALUES
  ('business_name',        'RENCILLE COMPUTER AND CELLPHONE REPAIR'),
  ('business_address',     ''),
  ('business_contact',     ''),
  ('low_stock_default',    '5'),
  ('session_idle_minutes', '30'),
  ('backup_reminder_days', '7'),
  ('last_backup_at',       '');

-- Update 0003: the starting expense categories (the same as in migrations/0003_expenses.sql). Category 10 is the
-- owner's personal withdrawals, kept apart from the business operating expenses (kind).
INSERT INTO expense_categories (id, name, kind, sort_order) VALUES
  (1, 'Rent', 'operating', 1),
  (2, 'Electricity', 'operating', 2),
  (3, 'Internet / WiFi', 'operating', 3),
  (4, 'Water', 'operating', 4),
  (5, 'Salaries / Wages', 'operating', 5),
  (6, 'Transportation', 'operating', 6),
  (7, 'Office Supplies', 'operating', 7),
  (8, 'Maintenance / Repairs', 'operating', 8),
  (9, 'Other Business Expenses', 'operating', 9),
  (10, 'Owner''s Personal Withdrawal', 'withdrawal', 10);
