CREATE TABLE IF NOT EXISTS categories (
    id SERIAL PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    slug VARCHAR(120) NOT NULL UNIQUE,
    description TEXT,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS products (
    id SERIAL PRIMARY KEY,
    category_id INTEGER NOT NULL REFERENCES categories(id) ON DELETE CASCADE,
    sku VARCHAR(64) NOT NULL UNIQUE,
    name VARCHAR(160) NOT NULL,
    price NUMERIC(12, 2) NOT NULL DEFAULT 0,
    stock INTEGER NOT NULL DEFAULT 0,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS customers (
    id SERIAL PRIMARY KEY,
    code VARCHAR(40) NOT NULL UNIQUE,
    name VARCHAR(140) NOT NULL,
    email VARCHAR(160) NOT NULL UNIQUE,
    phone VARCHAR(40),
    tier VARCHAR(32) NOT NULL DEFAULT 'standard',
    city VARCHAR(80),
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS orders (
    id SERIAL PRIMARY KEY,
    customer_id INTEGER NOT NULL REFERENCES customers(id) ON DELETE CASCADE,
    order_number VARCHAR(64) NOT NULL UNIQUE,
    status VARCHAR(32) NOT NULL DEFAULT 'pending',
    total_amount NUMERIC(12, 2) NOT NULL DEFAULT 0,
    ordered_at TIMESTAMP,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS order_items (
    id SERIAL PRIMARY KEY,
    order_id INTEGER NOT NULL REFERENCES orders(id) ON DELETE CASCADE,
    product_id INTEGER NOT NULL REFERENCES products(id) ON DELETE CASCADE,
    quantity INTEGER NOT NULL DEFAULT 1,
    unit_price NUMERIC(12, 2) NOT NULL DEFAULT 0,
    subtotal NUMERIC(12, 2) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);

INSERT INTO categories (id, name, slug, description, is_active) VALUES
    (1, 'Electronics', 'electronics', 'Audio, wearables, and workspace devices.', TRUE),
    (2, 'Office Gear', 'office-gear', 'Ergonomic accessories and desk essentials.', TRUE),
    (3, 'Accessories', 'accessories', 'Cables, adapters, and travel sleeves.', TRUE)
ON CONFLICT (id) DO NOTHING;

INSERT INTO products (id, category_id, sku, name, price, stock, is_active) VALUES
    (1, 1, 'ELC-001', 'Mechanical Keyboard 75%', 129.99, 45, TRUE),
    (2, 1, 'ELC-002', 'Noise-Canceling Headset', 199.50, 30, TRUE),
    (3, 2, 'OFC-001', 'Aluminum Laptop Stand', 54.00, 80, TRUE),
    (4, 2, 'OFC-002', 'Ergonomic Mouse Pad', 24.90, 120, TRUE),
    (5, 3, 'ACC-001', 'USB-C 8-in-1 Hub', 42.00, 65, TRUE),
    (6, 3, 'ACC-002', 'Braided Thunderbolt Cable', 29.00, 150, TRUE)
ON CONFLICT (id) DO NOTHING;

INSERT INTO customers (id, code, name, email, phone, tier, city) VALUES
    (1, 'CUST-1001', 'Alex Rivera', 'alex.rivera@example.com', '+1-555-0101', 'gold', 'Seattle'),
    (2, 'CUST-1002', 'Maya Lin', 'maya.lin@example.com', '+1-555-0102', 'platinum', 'Singapore'),
    (3, 'CUST-1003', 'Daniel Park', 'daniel.park@example.com', '+1-555-0103', 'standard', 'Austin'),
    (4, 'CUST-1004', 'Sofia Patel', 'sofia.patel@example.com', '+1-555-0104', 'silver', 'London')
ON CONFLICT (id) DO NOTHING;

INSERT INTO orders (id, customer_id, order_number, status, total_amount, ordered_at) VALUES
    (1, 1, 'ORD-2026-0001', 'paid', 183.99, CURRENT_TIMESTAMP - INTERVAL '5 days'),
    (2, 2, 'ORD-2026-0002', 'shipped', 241.50, CURRENT_TIMESTAMP - INTERVAL '4 days'),
    (3, 3, 'ORD-2026-0003', 'pending', 79.90, CURRENT_TIMESTAMP - INTERVAL '2 days'),
    (4, 4, 'ORD-2026-0004', 'delivered', 158.99, CURRENT_TIMESTAMP - INTERVAL '1 day'),
    (5, 1, 'ORD-2026-0005', 'paid', 84.00, CURRENT_TIMESTAMP)
ON CONFLICT (id) DO NOTHING;

INSERT INTO order_items (id, order_id, product_id, quantity, unit_price, subtotal) VALUES
    (1, 1, 1, 1, 129.99, 129.99),
    (2, 1, 3, 1, 54.00, 54.00),
    (3, 2, 2, 1, 199.50, 199.50),
    (4, 2, 5, 1, 42.00, 42.00),
    (5, 3, 4, 1, 24.90, 24.90),
    (6, 3, 6, 1, 29.00, 29.00),
    (7, 3, 4, 1, 26.00, 26.00),
    (8, 4, 1, 1, 129.99, 129.99),
    (9, 4, 6, 1, 29.00, 29.00),
    (10, 5, 5, 2, 42.00, 84.00)
ON CONFLICT (id) DO NOTHING;

SELECT setval(pg_get_serial_sequence('categories', 'id'), COALESCE((SELECT MAX(id) FROM categories), 1));
SELECT setval(pg_get_serial_sequence('products', 'id'), COALESCE((SELECT MAX(id) FROM products), 1));
SELECT setval(pg_get_serial_sequence('customers', 'id'), COALESCE((SELECT MAX(id) FROM customers), 1));
SELECT setval(pg_get_serial_sequence('orders', 'id'), COALESCE((SELECT MAX(id) FROM orders), 1));
SELECT setval(pg_get_serial_sequence('order_items', 'id'), COALESCE((SELECT MAX(id) FROM order_items), 1));

-- Dedicated read-only role for SyncDeck Gateway
DO $$
BEGIN
    IF NOT EXISTS (SELECT FROM pg_catalog.pg_roles WHERE rolname = 'syncdeck_readonly') THEN
        CREATE ROLE syncdeck_readonly LOGIN PASSWORD 'readonly_pass';
    END IF;
END
$$;

GRANT CONNECT ON DATABASE syncdeck_source TO syncdeck_readonly;
GRANT USAGE ON SCHEMA public TO syncdeck_readonly;
GRANT SELECT ON ALL TABLES IN SCHEMA public TO syncdeck_readonly;
ALTER DEFAULT PRIVILEGES IN SCHEMA public GRANT SELECT ON TABLES TO syncdeck_readonly;
