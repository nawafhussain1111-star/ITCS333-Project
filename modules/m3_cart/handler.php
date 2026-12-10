<?php
declare(strict_types=1);

/**
 * m3_cart — shopping cart module.
 * Author: Nawaf Husain (202403489)
 * Contract: contracts/cart.md
 *
 *   GET    /api/cart        list the current user's cart + total
 *   POST   /api/cart        add a product { product_id, qty }
 *   PATCH  /api/cart/{id}   change the qty of one cart line { qty }
 *   DELETE /api/cart/{id}   remove one cart line
 *
 * Every endpoint needs a logged-in user (session set by m1_auth).
 * A user can only see / change their own cart lines.
 */

$rest = $GLOBALS['__route']['rest'] ?? '';
$method = http_method();
$pdo = db();

/** Return the logged-in user's id, or stop with 401. */
function cart_user_id(): int
{
    if (empty($_SESSION['user_id'])) {
        send_error(401, 'AUTH_REQUIRED');
    }
    return (int) $_SESSION['user_id'];
}

/** Read a quantity from the request body; null if it is not a whole number >= 1. */
function cart_read_qty(array $body): ?int
{
    if (!isset($body['qty']) || !is_numeric($body['qty'])) {
        return null;
    }
    $qty = (float) $body['qty'];
    if ($qty < 1 || floor($qty) != $qty) {
        return null;
    }
    return (int) $qty;
}

/** Build one cart line in the shape the contract expects. */
function cart_line(int $id, int $productId, int $qty, $price): array
{
    $unitPrice = (float) $price;
    return [
        'id' => $id,
        'product_id' => $productId,
        'qty' => $qty,
        'unit_price' => $unitPrice,
        'subtotal' => round($unitPrice * $qty, 2),
    ];
}

/** Find one cart line (with its product price) that belongs to this user. */
function cart_find_line(PDO $pdo, int $lineId, int $userId)
{
    $stmt = $pdo->prepare(
        'SELECT c.id, c.product_id, c.qty, p.price
         FROM cart_items c
         JOIN products p ON p.id = c.product_id
         WHERE c.id = ? AND c.user_id = ?'
    );
    $stmt->execute([$lineId, $userId]);
    return $stmt->fetch();
}

// ---------- GET /api/cart ----------
if ($method === 'GET' && ($rest === '' || $rest === '/')) {
    $userId = cart_user_id();

    $stmt = $pdo->prepare(
        'SELECT c.id, c.product_id, c.qty, p.price
         FROM cart_items c
         JOIN products p ON p.id = c.product_id
         WHERE c.user_id = ?
         ORDER BY c.id'
    );
    $stmt->execute([$userId]);

    $lines = [];
    $total = 0.0;
    while ($row = $stmt->fetch()) {
        $line = cart_line((int) $row['id'], (int) $row['product_id'], (int) $row['qty'], $row['price']);
        $lines[] = $line;
        $total += $line['subtotal'];
    }

    send_json(200, ['data' => $lines, 'total' => round($total, 2)]);
}

// ---------- POST /api/cart ----------
if ($method === 'POST' && ($rest === '' || $rest === '/')) {
    $userId = cart_user_id();
    $body = json_body();

    $productId = param_id(isset($body['product_id']) ? (string) $body['product_id'] : null);
    if ($productId === null) {
        send_error(422, 'VALIDATION', ['fields' => ['product_id' => 'required']]);
    }
    $qty = cart_read_qty($body);
    if ($qty === null) {
        send_error(422, 'VALIDATION', ['fields' => ['qty' => 'must be >= 1']]);
    }

    // The product must exist.
    $stmt = $pdo->prepare('SELECT id, price FROM products WHERE id = ?');
    $stmt->execute([$productId]);
    $product = $stmt->fetch();
    if (!$product) {
        send_error(404, 'PRODUCT_NOT_FOUND');
    }

    // If the product is already in the cart, add to that line instead of making a duplicate.
    $stmt = $pdo->prepare('SELECT id, qty FROM cart_items WHERE user_id = ? AND product_id = ?');
    $stmt->execute([$userId, $productId]);
    $existing = $stmt->fetch();

    if ($existing) {
        $lineId = (int) $existing['id'];
        $qty = (int) $existing['qty'] + $qty;
        $pdo->prepare('UPDATE cart_items SET qty = ? WHERE id = ?')->execute([$qty, $lineId]);
    } else {
        $lineId = db_insert_and_get_id($pdo, 'cart_items', [
            'user_id' => $userId,
            'product_id' => $productId,
            'qty' => $qty,
        ]);
    }

    send_json(201, cart_line($lineId, $productId, $qty, $product['price']));
}

// ---------- PATCH /api/cart/{id} ----------
if ($method === 'PATCH' && preg_match('#^/(\d+)$#', $rest, $m)) {
    $userId = cart_user_id();
    $lineId = (int) $m[1];

    $line = cart_find_line($pdo, $lineId, $userId);
    if (!$line) {
        send_error(404, 'NOT_FOUND');
    }

    $qty = cart_read_qty(json_body());
    if ($qty === null) {
        send_error(422, 'VALIDATION', ['fields' => ['qty' => 'must be >= 1']]);
    }

    $pdo->prepare('UPDATE cart_items SET qty = ? WHERE id = ? AND user_id = ?')
        ->execute([$qty, $lineId, $userId]);

    send_json(200, cart_line($lineId, (int) $line['product_id'], $qty, $line['price']));
}

// ---------- DELETE /api/cart/{id} ----------
if ($method === 'DELETE' && preg_match('#^/(\d+)$#', $rest, $m)) {
    $userId = cart_user_id();
    $lineId = (int) $m[1];

    if (!cart_find_line($pdo, $lineId, $userId)) {
        send_error(404, 'NOT_FOUND');
    }

    $pdo->prepare('DELETE FROM cart_items WHERE id = ? AND user_id = ?')->execute([$lineId, $userId]);
    send_json(200, ['deleted' => true]);
}

// Anything else under /api/cart
send_error(404, 'NOT_FOUND');
