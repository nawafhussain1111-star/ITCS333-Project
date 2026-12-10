<?php
declare(strict_types=1);

/**
 * m4_orders — checkout and order history module.
 * Author: Nawaf Husain (202403489)
 * Contract: contracts/orders.md
 *
 *   POST /api/orders        checkout: turn the user's cart into an order
 *   GET  /api/orders        the user's order history
 *   GET  /api/orders/{id}   one order with its items (owner or admin only)
 *
 * Every endpoint needs a logged-in user (session set by m1_auth).
 * Checkout reads cart_items (owned by m3_cart), lowers product stock and empties the cart.
 */

$rest = $GLOBALS['__route']['rest'] ?? '';
$method = http_method();
$pdo = db();

/** Return the logged-in user's id, or stop with 401. */
function orders_user_id(): int
{
    if (empty($_SESSION['user_id'])) {
        send_error(401, 'AUTH_REQUIRED');
    }
    return (int) $_SESSION['user_id'];
}

/** True if this user is an admin. */
function orders_is_admin(PDO $pdo, int $userId): bool
{
    $stmt = $pdo->prepare('SELECT is_admin FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    return $row && (int) $row['is_admin'] === 1;
}

/** Build the full order shape (with items) that the contract expects. */
function orders_full(PDO $pdo, array $order): array
{
    $stmt = $pdo->prepare('SELECT product_id, qty, unit_price FROM order_items WHERE order_id = ? ORDER BY id');
    $stmt->execute([(int) $order['id']]);

    $items = [];
    while ($row = $stmt->fetch()) {
        $items[] = [
            'product_id' => (int) $row['product_id'],
            'qty' => (int) $row['qty'],
            'unit_price' => (float) $row['unit_price'],
        ];
    }

    return [
        'id' => (int) $order['id'],
        'user_id' => (int) $order['user_id'],
        'total' => (float) $order['total'],
        'created_at' => $order['created_at'],
        'items' => $items,
    ];
}

// ---------- POST /api/orders (checkout) ----------
if ($method === 'POST' && ($rest === '' || $rest === '/')) {
    $userId = orders_user_id();

    // Read the user's cart together with the current price and stock of each product.
    $stmt = $pdo->prepare(
        'SELECT c.product_id, c.qty, p.price, p.stock
         FROM cart_items c
         JOIN products p ON p.id = c.product_id
         WHERE c.user_id = ?
         ORDER BY c.id'
    );
    $stmt->execute([$userId]);
    $lines = $stmt->fetchAll();

    if (count($lines) === 0) {
        send_error(400, 'CART_EMPTY');
    }

    // Check stock for every line before changing anything.
    $total = 0.0;
    foreach ($lines as $line) {
        if ((int) $line['qty'] > (int) $line['stock']) {
            send_error(409, 'INSUFFICIENT_STOCK', ['product_id' => (int) $line['product_id']]);
        }
        $total += (float) $line['price'] * (int) $line['qty'];
    }
    $total = round($total, 2);
    $createdAt = gmdate('Y-m-d\TH:i:s\Z');

    // Do all the writes in one transaction: either the whole order is saved or nothing is.
    $pdo->beginTransaction();
    try {
        $orderId = db_insert_and_get_id($pdo, 'orders', [
            'user_id' => $userId,
            'total' => $total,
            'created_at' => $createdAt,
        ]);

        $addItem = $pdo->prepare('INSERT INTO order_items (order_id, product_id, qty, unit_price) VALUES (?, ?, ?, ?)');
        $lowerStock = $pdo->prepare('UPDATE products SET stock = stock - ? WHERE id = ?');
        foreach ($lines as $line) {
            $addItem->execute([$orderId, (int) $line['product_id'], (int) $line['qty'], (float) $line['price']]);
            $lowerStock->execute([(int) $line['qty'], (int) $line['product_id']]);
        }

        $pdo->prepare('DELETE FROM cart_items WHERE user_id = ?')->execute([$userId]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        send_error(500, 'SERVER_ERROR');
    }

    send_json(201, orders_full($pdo, [
        'id' => $orderId,
        'user_id' => $userId,
        'total' => $total,
        'created_at' => $createdAt,
    ]));
}

// ---------- GET /api/orders (history) ----------
if ($method === 'GET' && ($rest === '' || $rest === '/')) {
    $userId = orders_user_id();

    $stmt = $pdo->prepare('SELECT id, total, created_at FROM orders WHERE user_id = ? ORDER BY id');
    $stmt->execute([$userId]);

    $orders = [];
    while ($row = $stmt->fetch()) {
        $orders[] = [
            'id' => (int) $row['id'],
            'total' => (float) $row['total'],
            'created_at' => $row['created_at'],
        ];
    }

    send_json(200, ['data' => $orders]);
}

// ---------- GET /api/orders/{id} (detail) ----------
if ($method === 'GET' && preg_match('#^/(\d+)$#', $rest, $m)) {
    $userId = orders_user_id();

    $stmt = $pdo->prepare('SELECT id, user_id, total, created_at FROM orders WHERE id = ?');
    $stmt->execute([(int) $m[1]]);
    $order = $stmt->fetch();
    if (!$order) {
        send_error(404, 'NOT_FOUND');
    }

    // Only the owner of the order or an admin can see it.
    if ((int) $order['user_id'] !== $userId && !orders_is_admin($pdo, $userId)) {
        send_error(403, 'FORBIDDEN');
    }

    send_json(200, orders_full($pdo, $order));
}

// Anything else under /api/orders
send_error(404, 'NOT_FOUND');
