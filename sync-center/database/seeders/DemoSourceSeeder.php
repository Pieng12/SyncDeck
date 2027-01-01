<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DemoSourceSeeder extends Seeder
{
    public function run(): void
    {
        if (!Schema::hasTable('categories')) {
            return;
        }

        $now = now();

        if (DB::table('categories')->count() === 0) {
            DB::table('categories')->insert([
                ['id' => 1, 'name' => 'Electronics', 'slug' => 'electronics', 'description' => 'Audio, wearables, and workspace devices.', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
                ['id' => 2, 'name' => 'Office Gear', 'slug' => 'office-gear', 'description' => 'Ergonomic accessories and desk essentials.', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
                ['id' => 3, 'name' => 'Accessories', 'slug' => 'accessories', 'description' => 'Cables, adapters, and travel sleeves.', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ]);
        }

        if (DB::table('products')->count() === 0) {
            DB::table('products')->insert([
                ['id' => 1, 'category_id' => 1, 'sku' => 'ELC-001', 'name' => 'Mechanical Keyboard 75%', 'price' => 129.99, 'stock' => 45, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
                ['id' => 2, 'category_id' => 1, 'sku' => 'ELC-002', 'name' => 'Noise-Canceling Headset', 'price' => 199.50, 'stock' => 30, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
                ['id' => 3, 'category_id' => 2, 'sku' => 'OFC-001', 'name' => 'Aluminum Laptop Stand', 'price' => 54.00, 'stock' => 80, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
                ['id' => 4, 'category_id' => 2, 'sku' => 'OFC-002', 'name' => 'Ergonomic Mouse Pad', 'price' => 24.90, 'stock' => 120, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
                ['id' => 5, 'category_id' => 3, 'sku' => 'ACC-001', 'name' => 'USB-C 8-in-1 Hub', 'price' => 42.00, 'stock' => 65, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
                ['id' => 6, 'category_id' => 3, 'sku' => 'ACC-002', 'name' => 'Braided Thunderbolt Cable', 'price' => 29.00, 'stock' => 150, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ]);
        }

        if (DB::table('customers')->count() === 0) {
            DB::table('customers')->insert([
                ['id' => 1, 'code' => 'CUST-1001', 'name' => 'Alex Rivera', 'email' => 'alex.rivera@example.com', 'phone' => '+1-555-0101', 'tier' => 'gold', 'city' => 'Seattle', 'created_at' => $now, 'updated_at' => $now],
                ['id' => 2, 'code' => 'CUST-1002', 'name' => 'Maya Lin', 'email' => 'maya.lin@example.com', 'phone' => '+1-555-0102', 'tier' => 'platinum', 'city' => 'Singapore', 'created_at' => $now, 'updated_at' => $now],
                ['id' => 3, 'code' => 'CUST-1003', 'name' => 'Daniel Park', 'email' => 'daniel.park@example.com', 'phone' => '+1-555-0103', 'tier' => 'standard', 'city' => 'Austin', 'created_at' => $now, 'updated_at' => $now],
                ['id' => 4, 'code' => 'CUST-1004', 'name' => 'Sofia Patel', 'email' => 'sofia.patel@example.com', 'phone' => '+1-555-0104', 'tier' => 'silver', 'city' => 'London', 'created_at' => $now, 'updated_at' => $now],
            ]);
        }

        if (DB::table('orders')->count() === 0) {
            DB::table('orders')->insert([
                ['id' => 1, 'customer_id' => 1, 'order_number' => 'ORD-2026-0001', 'status' => 'paid', 'total_amount' => 183.99, 'ordered_at' => $now->copy()->subDays(5), 'created_at' => $now, 'updated_at' => $now],
                ['id' => 2, 'customer_id' => 2, 'order_number' => 'ORD-2026-0002', 'status' => 'shipped', 'total_amount' => 241.50, 'ordered_at' => $now->copy()->subDays(4), 'created_at' => $now, 'updated_at' => $now],
                ['id' => 3, 'customer_id' => 3, 'order_number' => 'ORD-2026-0003', 'status' => 'pending', 'total_amount' => 79.90, 'ordered_at' => $now->copy()->subDays(2), 'created_at' => $now, 'updated_at' => $now],
                ['id' => 4, 'customer_id' => 4, 'order_number' => 'ORD-2026-0004', 'status' => 'delivered', 'total_amount' => 158.99, 'ordered_at' => $now->copy()->subDay(), 'created_at' => $now, 'updated_at' => $now],
                ['id' => 5, 'customer_id' => 1, 'order_number' => 'ORD-2026-0005', 'status' => 'paid', 'total_amount' => 84.00, 'ordered_at' => $now, 'created_at' => $now, 'updated_at' => $now],
            ]);
        }

        if (DB::table('order_items')->count() === 0) {
            DB::table('order_items')->insert([
                ['id' => 1, 'order_id' => 1, 'product_id' => 1, 'quantity' => 1, 'unit_price' => 129.99, 'subtotal' => 129.99, 'created_at' => $now, 'updated_at' => $now],
                ['id' => 2, 'order_id' => 1, 'product_id' => 3, 'quantity' => 1, 'unit_price' => 54.00, 'subtotal' => 54.00, 'created_at' => $now, 'updated_at' => $now],
                ['id' => 3, 'order_id' => 2, 'product_id' => 2, 'quantity' => 1, 'unit_price' => 199.50, 'subtotal' => 199.50, 'created_at' => $now, 'updated_at' => $now],
                ['id' => 4, 'order_id' => 2, 'product_id' => 5, 'quantity' => 1, 'unit_price' => 42.00, 'subtotal' => 42.00, 'created_at' => $now, 'updated_at' => $now],
                ['id' => 5, 'order_id' => 3, 'product_id' => 4, 'quantity' => 1, 'unit_price' => 24.90, 'subtotal' => 24.90, 'created_at' => $now, 'updated_at' => $now],
                ['id' => 6, 'order_id' => 3, 'product_id' => 6, 'quantity' => 1, 'unit_price' => 29.00, 'subtotal' => 29.00, 'created_at' => $now, 'updated_at' => $now],
                ['id' => 7, 'order_id' => 3, 'product_id' => 4, 'quantity' => 1, 'unit_price' => 26.00, 'subtotal' => 26.00, 'created_at' => $now, 'updated_at' => $now],
                ['id' => 8, 'order_id' => 4, 'product_id' => 1, 'quantity' => 1, 'unit_price' => 129.99, 'subtotal' => 129.99, 'created_at' => $now, 'updated_at' => $now],
                ['id' => 9, 'order_id' => 4, 'product_id' => 6, 'quantity' => 1, 'unit_price' => 29.00, 'subtotal' => 29.00, 'created_at' => $now, 'updated_at' => $now],
                ['id' => 10, 'order_id' => 5, 'product_id' => 5, 'quantity' => 2, 'unit_price' => 42.00, 'subtotal' => 84.00, 'created_at' => $now, 'updated_at' => $now],
            ]);
        }
    }
}
