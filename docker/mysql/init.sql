CREATE TABLE IF NOT EXISTS categories (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    slug VARCHAR(120) NOT NULL UNIQUE,
    description TEXT,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS products (
    id INT AUTO_INCREMENT PRIMARY KEY,
    category_id INT NOT NULL,
    sku VARCHAR(64) NOT NULL UNIQUE,
    name VARCHAR(160) NOT NULL,
    price DECIMAL(12, 2) NOT NULL DEFAULT 0,
    stock INT NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS customers (
    id INT AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(40) NOT NULL UNIQUE,
    name VARCHAR(140) NOT NULL,
    email VARCHAR(160) NOT NULL UNIQUE,
    phone VARCHAR(40),
    tier VARCHAR(32) NOT NULL DEFAULT 'standard',
    city VARCHAR(80),
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS orders (
    id INT AUTO_INCREMENT PRIMARY KEY,
    customer_id INT NOT NULL,
    order_number VARCHAR(64) NOT NULL UNIQUE,
    status VARCHAR(32) NOT NULL DEFAULT 'pending',
    total_amount DECIMAL(12, 2) NOT NULL DEFAULT 0,
    ordered_at TIMESTAMP NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS order_items (
    id INT AUTO_INCREMENT PRIMARY KEY,
    order_id INT NOT NULL,
    product_id INT NOT NULL,
    quantity INT NOT NULL DEFAULT 1,
    unit_price DECIMAL(12, 2) NOT NULL DEFAULT 0,
    subtotal DECIMAL(12, 2) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
    FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
);

INSERT IGNORE INTO categories (id, name, slug, description, is_active) VALUES
    (1, 'Electronics', 'electronics', 'Audio, wearables, and workspace devices.', 1),
    (2, 'Office Gear', 'office-gear', 'Ergonomic accessories and desk essentials.', 1),
    (3, 'Accessories', 'accessories', 'Cables, adapters, and travel sleeves.', 1);

INSERT IGNORE INTO products (id, category_id, sku, name, price, stock, is_active) VALUES
    (1, 1, 'ELC-001', 'Mechanical Keyboard 75%', 129.99, 45, 1),
    (2, 1, 'ELC-002', 'Noise-Canceling Headset', 199.50, 30, 1),
    (3, 2, 'OFC-001', 'Aluminum Laptop Stand', 54.00, 80, 1),
    (4, 2, 'OFC-002', 'Ergonomic Mouse Pad', 24.90, 120, 1),
    (5, 3, 'ACC-001', 'USB-C 8-in-1 Hub', 42.00, 65, 1),
    (6, 3, 'ACC-002', 'Braided Thunderbolt Cable', 29.00, 150, 1);

INSERT IGNORE INTO customers (id, code, name, email, phone, tier, city) VALUES
    (1, 'CUST-1001', 'Alex Rivera', 'alex.rivera@example.com', '+1-555-0101', 'gold', 'Seattle'),
    (2, 'CUST-1002', 'Maya Lin', 'maya.lin@example.com', '+1-555-0102', 'platinum', 'Singapore'),
    (3, 'CUST-1003', 'Daniel Park', 'daniel.park@example.com', '+1-555-0103', 'standard', 'Austin'),
    (4, 'CUST-1004', 'Sofia Patel', 'sofia.patel@example.com', '+1-555-0104', 'silver', 'London');

INSERT IGNORE INTO orders (id, customer_id, order_number, status, total_amount, ordered_at) VALUES
    (1, 1, 'ORD-2026-0001', 'paid', 183.99, DATE_SUB(NOW(), INTERVAL 5 DAY)),
    (2, 2, 'ORD-2026-0002', 'shipped', 241.50, DATE_SUB(NOW(), INTERVAL 4 DAY)),
    (3, 3, 'ORD-2026-0003', 'pending', 79.90, DATE_SUB(NOW(), INTERVAL 2 DAY)),
    (4, 4, 'ORD-2026-0004', 'delivered', 158.99, DATE_SUB(NOW(), INTERVAL 1 DAY)),
    (5, 1, 'ORD-2026-0005', 'paid', 84.00, NOW());

INSERT IGNORE INTO order_items (id, order_id, product_id, quantity, unit_price, subtotal) VALUES
    (1, 1, 1, 1, 129.99, 129.99),
    (2, 1, 3, 1, 54.00, 54.00),
    (3, 2, 2, 1, 199.50, 199.50),
    (4, 2, 5, 1, 42.00, 42.00),
    (5, 3, 4, 1, 24.90, 24.90),
    (6, 3, 6, 1, 29.00, 29.00),
    (7, 3, 4, 1, 26.00, 26.00),
    (8, 4, 1, 1, 129.99, 129.99),
    (9, 4, 6, 1, 29.00, 29.00),
    (10, 5, 5, 2, 42.00, 84.00);
