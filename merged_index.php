<?php
// e_store.php
// Single-file e-store app with automatic DB + table creation (for local/dev use).
// Set DB credentials below:
$db_host = '127.0.0.1';
$db_user = 'root';
$db_pass = '';   // set your MySQL password if any
$db_name = 'e_store';
$dsn_no_db = "mysql:host=$db_host;charset=utf8mb4";
$dsn_with_db = "mysql:host=$db_host;dbname=$db_name;charset=utf8mb4";

// -------------------- Bootstrap: create DB and tables if missing --------------------
function init_db_and_schema($dsn_no_db, $db_user, $db_pass, $db_name, $dsn_with_db) {
    try {
        // Connect without specifying database to create database if needed
        $pdo = new PDO($dsn_no_db, $db_user, $db_pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        // Create database if not exists
        $pdo->exec("CREATE DATABASE IF NOT EXISTS `" . addslashes($db_name) . "` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    } catch (PDOException $e) {
        die("Could not create database: " . htmlspecialchars($e->getMessage()));
    }

    try {
        // Connect to the newly created database
        $pdo = new PDO($dsn_with_db, $db_user, $db_pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);

        // Create tables (if not exists)
        $sqls = [

            // users
            "CREATE TABLE IF NOT EXISTS users (
                id INT AUTO_INCREMENT PRIMARY KEY,
                username VARCHAR(100) UNIQUE NOT NULL,
                password VARCHAR(255) NOT NULL,
                is_admin TINYINT(1) DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

            // categories
            "CREATE TABLE IF NOT EXISTS categories (
                id INT AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(100) UNIQUE NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

            // products
            "CREATE TABLE IF NOT EXISTS products (
                id INT AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(255) NOT NULL,
                description TEXT,
                price DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                stock INT DEFAULT 0,
                category_id INT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

            // cart
            "CREATE TABLE IF NOT EXISTS cart (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                product_id INT NOT NULL,
                quantity INT DEFAULT 1,
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

            // orders
            "CREATE TABLE IF NOT EXISTS orders (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT,
                total DECIMAL(10,2) NOT NULL,
                status ENUM('Pending','Completed') DEFAULT 'Pending',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

            // order_items
            "CREATE TABLE IF NOT EXISTS order_items (
                id INT AUTO_INCREMENT PRIMARY KEY,
                order_id INT,
                product_id INT,
                quantity INT,
                price DECIMAL(10,2),
                FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
                FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        ];

        foreach ($sqls as $s) {
            $pdo->exec($s);
        }

        // Seed minimal data: categories
        $categories = ['Fruits','Vegetables','Dairy','Snacks'];
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM categories");
        $stmt->execute();
        if ($stmt->fetchColumn() == 0) {
            $ins = $pdo->prepare("INSERT INTO categories (name) VALUES (?)");
            foreach ($categories as $c) $ins->execute([$c]);
        }

        // Seed minimal products (if none)
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM products");
        $stmt->execute();
        if ($stmt->fetchColumn() == 0) {
            // Attempt to find category ids (fallback to NULL)
            $catIds = [];
            $q = $pdo->query("SELECT id, name FROM categories")->fetchAll();
            foreach ($q as $r) $catIds[$r['name']] = $r['id'];

            $insP = $pdo->prepare("INSERT INTO products (name, description, price, stock, category_id) VALUES (?, ?, ?, ?, ?)");
            $insP->execute(['Apple', 'Fresh apples (1kg)', 2.50, 50, $catIds['Fruits'] ?? null]);
            $insP->execute(['Banana', 'Sweet bananas (1 dozen)', 1.20, 100, $catIds['Fruits'] ?? null]);
            $insP->execute(['Milk', '1L whole milk', 3.00, 30, $catIds['Dairy'] ?? null]);
            $insP->execute(['Potato Chips', 'Crispy chips 100g', 5.00, 75, $catIds['Snacks'] ?? null]);
        }

        // Seed admin user (username: admin, password: password)
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE username = ?");
        $stmt->execute(['admin']);
        if ($stmt->fetchColumn() == 0) {
            $hash = password_hash('password', PASSWORD_BCRYPT);
            $pdo->prepare("INSERT INTO users (username, password, is_admin) VALUES (?, ?, 1)")->execute(['admin', $hash]);
        }

        return $pdo;

    } catch (PDOException $e) {
        die("DB Init Error: " . htmlspecialchars($e->getMessage()));
    }
}

// initialize DB and get PDO
$pdo = init_db_and_schema($dsn_no_db, $db_user, $db_pass, $db_name, $dsn_with_db);

// -------------------- Basic app helpers --------------------
session_start();

function is_logged_in() {
    return isset($_SESSION['user_id']);
}
function is_admin() {
    return is_logged_in() && !empty($_SESSION['is_admin']);
}
function redirect($url) {
    header("Location: $url");
    exit;
}
function get_cart_count($pdo) {
    if (!is_logged_in()) return 0;
    $stmt = $pdo->prepare("SELECT SUM(quantity) FROM cart WHERE user_id = ?");
    $stmt->execute([$_SESSION['user_id']]);
    return (int)($stmt->fetchColumn() ?: 0);
}

// -------------------- Simple router (use ?page=...) --------------------
$page = $_GET['page'] ?? 'home';

// AJAX add to cart endpoint
if ($page === 'cart_add' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!is_logged_in()) { http_response_code(401); echo 'Please log in.'; exit; }
    $pid = (int)($_POST['pid'] ?? 0);
    $user_id = $_SESSION['user_id'];
    if ($pid > 0) {
        $stmt = $pdo->prepare("SELECT * FROM cart WHERE user_id = ? AND product_id = ?");
        $stmt->execute([$user_id, $pid]);
        $item = $stmt->fetch();
        if ($item) {
            $pdo->prepare("UPDATE cart SET quantity = quantity + 1 WHERE id = ?")->execute([$item['id']]);
        } else {
            $pdo->prepare("INSERT INTO cart (user_id, product_id, quantity) VALUES (?, ?, 1)")->execute([$user_id, $pid]);
        }
        echo 'Item added.';
    } else {
        http_response_code(400);
        echo 'Invalid product.';
    }
    exit;
}

// logout
if ($page === 'logout') {
    session_destroy();
    redirect('?page=login');
}

// Handle POSTs for login/register/cart/checkout/admin actions
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($page === 'login') {
        if (is_logged_in()) redirect('?page=home');
        $username = trim($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';
        $stmt = $pdo->prepare("SELECT * FROM users WHERE username = ?");
        $stmt->execute([$username]);
        $user = $stmt->fetch();
        if ($user && password_verify($password, $user['password'])) {
            $_SESSION['user_id'] = $user['id'];
            $_SESSION['username'] = $user['username'];
            $_SESSION['is_admin'] = $user['is_admin'];
            redirect('?page=home');
        } else {
            $error = "Invalid credentials";
        }
    }

    if ($page === 'register') {
        if (is_logged_in()) redirect('?page=home');
        $username = trim($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';
        $confirm = $_POST['confirm_password'] ?? '';
        if (empty($username) || empty($password)) {
            $error = "All fields are required.";
        } elseif ($password !== $confirm) {
            $error = "Passwords do not match.";
        } else {
            $stmt = $pdo->prepare("SELECT id FROM users WHERE username = ?");
            $stmt->execute([$username]);
            if ($stmt->fetch()) {
                $error = "Username already taken.";
            } else {
                $hash = password_hash($password, PASSWORD_BCRYPT);
                $pdo->prepare("INSERT INTO users (username, password, is_admin) VALUES (?, ?, 0)")->execute([$username, $hash]);
                $_SESSION['user_id'] = $pdo->lastInsertId();
                $_SESSION['username'] = $username;
                $_SESSION['is_admin'] = 0;
                redirect('?page=home');
            }
        }
    }

    if ($page === 'cart' && isset($_POST['action']) && $_POST['action'] === 'update') {
        if (!is_logged_in()) redirect('?page=login');
        $pid = (int)$_POST['pid'];
        $qty = (int)$_POST['qty'];
        if ($qty > 0) {
            $pdo->prepare("UPDATE cart SET quantity = ? WHERE user_id = ? AND product_id = ?")->execute([$qty, $_SESSION['user_id'], $pid]);
        } else {
            $pdo->prepare("DELETE FROM cart WHERE user_id = ? AND product_id = ?")->execute([$_SESSION['user_id'], $pid]);
        }
        redirect('?page=cart');
    }

    if ($page === 'checkout') {
        if (!is_logged_in()) redirect('?page=login');
        $cart = $pdo->prepare("SELECT c.*, p.name, p.price, p.stock FROM cart c JOIN products p ON c.product_id = p.id WHERE c.user_id = ?");
        $cart->execute([$_SESSION['user_id']]);
        $items = $cart->fetchAll();
        if (empty($items)) redirect('?page=cart');

        $can_checkout = true;
        foreach ($items as $i) if ($i['quantity'] > $i['stock']) { $can_checkout = false; break; }
        if ($can_checkout) {
            $total = 0; foreach ($items as $i) $total += $i['price'] * $i['quantity'];
            $pdo->beginTransaction();
            try {
                $stmt = $pdo->prepare("INSERT INTO orders (user_id, total) VALUES (?, ?)");
                $stmt->execute([$_SESSION['user_id'], $total]);
                $order_id = $pdo->lastInsertId();
                $item_stmt = $pdo->prepare("INSERT INTO order_items (order_id, product_id, quantity, price) VALUES (?, ?, ?, ?)");
                $update_stock = $pdo->prepare("UPDATE products SET stock = stock - ? WHERE id = ?");
                foreach ($items as $i) {
                    $item_stmt->execute([$order_id, $i['product_id'], $i['quantity'], $i['price']]);
                    $update_stock->execute([$i['quantity'], $i['product_id']]);
                }
                $pdo->prepare("DELETE FROM cart WHERE user_id = ?")->execute([$_SESSION['user_id']]);
                $pdo->commit();
                redirect('?page=orders&success=1');
            } catch (Exception $e) {
                $pdo->rollBack();
                redirect('?page=cart&error=checkout');
            }
        } else {
            redirect('?page=cart&error=stock');
        }
    }

    // Admin: add/edit/update
    if (str_starts_with($page, 'admin_')) {
        if (!is_admin()) redirect('?page=login');
        if ($page === 'admin_add_product') {
            $name = $_POST['name'] ?? '';
            $price = $_POST['price'] ?? 0;
            $stock = $_POST['stock'] ?? 0;
            $cat_id = $_POST['category_id'] ?: null;
            $pdo->prepare("INSERT INTO products (name, description, price, stock, category_id) VALUES (?, ?, ?, ?, ?)")->execute([$name, $_POST['description'] ?? '', $price, $stock, $cat_id]);
            redirect('?page=admin_products');
        }
        if ($page === 'admin_edit_product') {
            $id = (int)($_POST['id'] ?? 0);
            $name = $_POST['name'] ?? '';
            $price = $_POST['price'] ?? 0;
            $stock = $_POST['stock'] ?? 0;
            $cat_id = $_POST['category_id'] ?: null;
            $pdo->prepare("UPDATE products SET name = ?, description = ?, price = ?, stock = ?, category_id = ? WHERE id = ?")->execute([$name, $_POST['description'] ?? '', $price, $stock, $cat_id, $id]);
            redirect('?page=admin_products');
        }
        if ($page === 'admin_orders' && isset($_POST['update_status'])) {
            $order_id = (int)$_POST['order_id'];
            $status = $_POST['status'];
            if (in_array($status, ['Pending','Completed'])) $pdo->prepare("UPDATE orders SET status = ? WHERE id = ?")->execute([$status, $order_id]);
            redirect('?page=admin_orders');
        }
    }
}

// -------------------- Render header/footer --------------------
function render_header($pdo) {
    ?>
    <!doctype html>
    <html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width,initial-scale=1">
        <title>E-Store</title>
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
        <style>
            body { padding-bottom:70px; display:flex; flex-direction:column; min-height:100vh; }
            .container{ flex:1; }
            footer{ position:fixed; bottom:0; width:100%; height:60px; line-height:60px; }
            .card{ height:100%; }
            .card-title{ font-size:1.15rem; font-weight:bold; }
        </style>
    </head>
    <body>
    <nav class="navbar navbar-expand-lg navbar-dark bg-primary mb-4">
      <div class="container">
        <a class="navbar-brand" href="?page=home">E-Store</a>
        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#nav"><span class="navbar-toggler-icon"></span></button>
        <div class="collapse navbar-collapse" id="nav">
          <div class="navbar-nav ms-auto">
            <?php if (is_logged_in()): ?>
              <a class="nav-link" href="?page=cart">Cart (<?= get_cart_count($pdo) ?>)</a>
              <?php if (is_admin()): ?>
                <a class="nav-link" href="?page=admin">Admin</a>
              <?php else: ?>
                <a class="nav-link" href="?page=orders">My Orders</a>
              <?php endif; ?>
              <a class="nav-link" href="?page=logout">Logout (<?= htmlspecialchars($_SESSION['username']) ?>)</a>
            <?php else: ?>
              <a class="nav-link" href="?page=login">Login</a>
              <a class="nav-link" href="?page=register">Register</a>
            <?php endif; ?>
          </div>
        </div>
      </div>
    </nav>
    <div class="container">
    <?php
}

function render_footer() {
    ?>
    </div>
    <footer class="text-center mt-4 py-3 bg-light"><p>&copy; <?= date('Y') ?> E-Store</p></footer>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
    document.addEventListener('click', function(e) {
        if (e.target && e.target.classList.contains('add-to-cart')) {
            const pid = e.target.dataset.pid;
            fetch('?page=cart_add', {
                method: 'POST',
                headers: {'Content-Type':'application/x-www-form-urlencoded'},
                body: 'pid=' + encodeURIComponent(pid)
            }).then(r => {
                if (r.ok) location.reload(); else alert('Failed to add to cart. You may need to log in.');
            }).catch(err => { console.error(err); alert('An error occurred.'); });
        }
    });
    </script>
    </body>
    </html>
    <?php
}

// -------------------- Views --------------------
render_header($pdo);

if ($page === 'home') {
    // categories + products
    try {
        $cats = $pdo->query("SELECT * FROM categories ORDER BY name")->fetchAll();
    } catch (PDOException $e) {
        die("DB Error: " . htmlspecialchars($e->getMessage()));
    }
    $cat_id = (int)($_GET['cat_id'] ?? 0);
    $sql = "SELECT * FROM products WHERE stock > 0";
    $params = [];
    if ($cat_id) { $sql .= " AND category_id = ?"; $params[] = $cat_id; }
    $sql .= " ORDER BY name";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $products = $stmt->fetchAll();
    ?>
    <h2>Products</h2>
    <div class="mb-3">
      <a href="?page=home" class="btn btn-outline-primary <?= !$cat_id ? 'active' : '' ?>">All Products</a>
      <?php foreach ($cats as $cat): ?>
        <a href="?page=home&cat_id=<?= $cat['id'] ?>" class="btn btn-outline-primary <?= $cat_id == $cat['id'] ? 'active' : '' ?>"><?= htmlspecialchars($cat['name']) ?></a>
      <?php endforeach; ?>
    </div>
    <div class="row">
      <?php if (empty($products)): ?>
        <p>No products found.</p>
      <?php else: foreach ($products as $p): ?>
        <div class="col-md-4 mb-3">
          <div class="card">
            <div class="card-body">
              <h5 class="card-title"><?= htmlspecialchars($p['name']) ?></h5>
              <p class="card-text">Price: ₹<?= number_format($p['price'],2) ?></p>
              <p class="card-text"><small>Stock: <?= $p['stock'] ?></small></p>
              <?php if (is_logged_in()): ?>
                <button class="btn btn-primary add-to-cart" data-pid="<?= $p['id'] ?>">Add to Cart</button>
              <?php else: ?>
                <a href="?page=login" class="btn btn-primary">Login to Buy</a>
              <?php endif; ?>
            </div>
          </div>
        </div>
      <?php endforeach; endif; ?>
    </div>
    <?php
}

elseif ($page === 'login') {
    if (is_logged_in()) redirect('?page=home');
    ?>
    <h2>Login</h2>
    <?php if ($error): ?><div class="alert alert-danger"><?= htmlspecialchars($error) ?></div><?php endif; ?>
    <form method="post">
      <div class="mb-3"><label>Username</label><input class="form-control" name="username" required></div>
      <div class="mb-3"><label>Password</label><input type="password" class="form-control" name="password" required></div>
      <button class="btn btn-primary">Login</button>
    </form>
    <?php
}

elseif ($page === 'register') {
    if (is_logged_in()) redirect('?page=home');
    ?>
    <h2>Register</h2>
    <?php if ($error): ?><div class="alert alert-danger"><?= htmlspecialchars($error) ?></div><?php endif; ?>
    <form method="post">
      <div class="mb-3"><label>Username</label><input class="form-control" name="username" required value="<?= htmlspecialchars($_POST['username'] ?? '') ?>"></div>
      <div class="mb-3"><label>Password</label><input type="password" class="form-control" name="password" required></div>
      <div class="mb-3"><label>Confirm Password</label><input type="password" class="form-control" name="confirm_password" required></div>
      <button class="btn btn-primary">Register</button>
    </form>
    <?php
}

elseif ($page === 'cart') {
    if (!is_logged_in()) redirect('?page=login');
    if (isset($_GET['remove'])) {
        $pid = (int)$_GET['remove'];
        $pdo->prepare("DELETE FROM cart WHERE user_id = ? AND product_id = ?")->execute([$_SESSION['user_id'], $pid]);
        redirect('?page=cart');
    }
    $stmt = $pdo->prepare("SELECT c.*, p.name, p.price, p.stock, c.product_id FROM cart c JOIN products p ON c.product_id = p.id WHERE c.user_id = ?");
    $stmt->execute([$_SESSION['user_id']]);
    $items = $stmt->fetchAll();
    $total = 0;
    ?>
    <h2>Your Cart</h2>
    <?php if (isset($_GET['error']) && $_GET['error'] == 'stock'): ?><div class="alert alert-danger">Not enough stock for one or more items.</div><?php endif; ?>
    <?php if (empty($items)): ?>
      <p>Your cart is empty. <a href="?page=home">Shop now</a></p>
    <?php else: ?>
      <table class="table"><thead><tr><th>Product</th><th>Price</th><th>Qty</th><th>Total</th><th></th></tr></thead><tbody>
        <?php foreach ($items as $i): $sub = $i['price'] * $i['quantity']; $total += $sub; ?>
          <tr class="<?= ($i['quantity'] > $i['stock']) ? 'table-danger' : '' ?>">
            <td><?= htmlspecialchars($i['name']) ?></td>
            <td>₹<?= $i['price'] ?></td>
            <td>
              <form method="post" class="d-inline">
                <input type="hidden" name="action" value="update">
                <input type="hidden" name="pid" value="<?= $i['product_id'] ?>">
                <input type="number" name="qty" value="<?= $i['quantity'] ?>" min="0" max="<?= $i['stock'] ?>" style="width:70px">
                <button class="btn btn-sm btn-primary">Update</button>
              </form>
              <?php if ($i['quantity'] > $i['stock']): ?><small class="text-danger d-block">Only <?= $i['stock'] ?> in stock!</small><?php endif; ?>
            </td>
            <td>₹<?= number_format($sub,2) ?></td>
            <td><a href="?page=cart&remove=<?= $i['product_id'] ?>" class="btn btn-sm btn-danger">Remove</a></td>
          </tr>
        <?php endforeach; ?>
      </tbody></table>
      <h4>Total: ₹<?= number_format($total,2) ?></h4>
      <a href="?page=checkout" class="btn btn-success">Proceed to Checkout</a>
    <?php endif; ?>
    <?php
}

elseif ($page === 'checkout') {
    if (!is_logged_in()) redirect('?page=login');
    $cart = $pdo->prepare("SELECT c.*, p.name, p.price, p.stock FROM cart c JOIN products p ON c.product_id = p.id WHERE c.user_id = ?");
    $cart->execute([$_SESSION['user_id']]);
    $items = $cart->fetchAll();
    if (empty($items)) redirect('?page=cart');
    $total = array_sum(array_map(fn($i)=>$i['price']*$i['quantity'], $items));
    ?>
    <h2>Checkout Summary</h2>
    <table class="table"><thead><tr><th>Item</th><th>Qty</th><th>Price</th><th>Total</th></tr></thead>
      <tbody>
        <?php foreach ($items as $i): ?>
          <tr class="<?= $i['quantity'] > $i['stock'] ? 'table-danger' : '' ?>">
            <td><?= htmlspecialchars($i['name']) ?></td>
            <td><?= $i['quantity'] ?></td>
            <td>₹<?= $i['price'] ?></td>
            <td>₹<?= $i['price'] * $i['quantity'] ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
      <tfoot><tr><th colspan="3" class="text-end">Total</th><th>₹<?= number_format($total,2) ?></th></tr></tfoot>
    </table>
    <form method="post"><button class="btn btn-success btn-lg">Place Order</button></form>
    <?php
}

elseif ($page === 'orders') {
    if (!is_logged_in()) redirect('?page=login');
    $stmt = $pdo->prepare("SELECT * FROM orders WHERE user_id = ? ORDER BY created_at DESC");
    $stmt->execute([$_SESSION['user_id']]);
    $orders = $stmt->fetchAll();
    $order_ids = array_column($orders, 'id');
    $items = [];
    if (!empty($order_ids)) {
        $placeholders = implode(',', array_fill(0, count($order_ids), '?'));
        $item_stmt = $pdo->prepare("SELECT oi.*, p.name FROM order_items oi JOIN products p ON oi.product_id = p.id WHERE oi.order_id IN ($placeholders)");
        $item_stmt->execute($order_ids);
        foreach ($item_stmt->fetchAll() as $it) $items[$it['order_id']][] = $it;
    }
    ?>
    <h2>My Orders</h2>
    <?php if (isset($_GET['success'])): ?><div class="alert alert-success">Order placed successfully!</div><?php endif; ?>
    <?php if (empty($orders)): ?><p>No orders yet.</p><?php else: ?>
      <div class="accordion" id="ordersAccordion">
      <?php foreach ($orders as $order): ?>
        <div class="accordion-item">
          <h2 class="accordion-header" id="h<?= $order['id'] ?>">
            <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#c<?= $order['id'] ?>">
              Order #<?= $order['id'] ?> | Total: ₹<?= number_format($order['total'],2) ?> | Status: <?= htmlspecialchars($order['status']) ?> | <?= date('d M Y, H:i', strtotime($order['created_at'])) ?>
            </button>
          </h2>
          <div id="c<?= $order['id'] ?>" class="accordion-collapse collapse" data-bs-parent="#ordersAccordion">
            <div class="accordion-body">
              <table class="table table-sm"><thead><tr><th>Product</th><th>Qty</th><th>Price</th><th>Subtotal</th></tr></thead><tbody>
                <?php foreach ($items[$order['id']] ?? [] as $it): ?>
                  <tr><td><?= htmlspecialchars($it['name']) ?></td><td><?= $it['quantity'] ?></td><td>₹<?= number_format($it['price'],2) ?></td><td>₹<?= number_format($it['price']*$it['quantity'],2) ?></td></tr>
                <?php endforeach; ?>
              </tbody></table>
            </div>
          </div>
        </div>
      <?php endforeach; ?>
      </div>
    <?php endif; ?>
    <?php
}

elseif ($page === 'admin') {
    if (!is_admin()) redirect('?page=login');
    $product_count = $pdo->query("SELECT COUNT(*) FROM products")->fetchColumn();
    $order_count = $pdo->query("SELECT COUNT(*) FROM orders WHERE status = 'Pending'")->fetchColumn();
    ?>
    <h2>Admin Dashboard</h2>
    <div class="row">
      <div class="col-md-4"><div class="card text-white bg-primary mb-3"><div class="card-body"><h5 class="card-title">Manage Products</h5><p class="card-text">Total Products: <?= $product_count ?></p><a href="?page=admin_products" class="btn btn-light">Go to Products</a></div></div></div>
      <div class="col-md-4"><div class="card text-white bg-warning mb-3"><div class="card-body"><h5 class="card-title">Pending Orders</h5><p class="card-text">Pending Orders: <?= $order_count ?></p><a href="?page=admin_orders" class="btn btn-light">View Orders</a></div></div></div>
    </div>
    <?php
}

elseif ($page === 'admin_products') {
    if (!is_admin()) redirect('?page=login');
    $stmt = $pdo->query("SELECT p.*, c.name AS category_name FROM products p LEFT JOIN categories c ON p.category_id = c.id ORDER BY p.name");
    $products = $stmt->fetchAll();
    ?>
    <h2>Manage Products</h2>
    <a href="?page=admin_add_product" class="btn btn-success mb-3">Add New Product</a>
    <?php if (isset($_GET['error']) && $_GET['error']=='delete'): ?><div class="alert alert-danger">Could not delete product.</div><?php endif; ?>
    <table class="table table-bordered table-striped"><thead><tr><th>ID</th><th>Name</th><th>Category</th><th>Price</th><th>Stock</th><th>Actions</th></tr></thead><tbody>
      <?php foreach ($products as $p): ?>
        <tr>
          <td><?= $p['id'] ?></td>
          <td><?= htmlspecialchars($p['name']) ?></td>
          <td><?= htmlspecialchars($p['category_name'] ?? 'N/A') ?></td>
          <td>₹<?= $p['price'] ?></td>
          <td><?= $p['stock'] ?></td>
          <td>
            <a href="?page=admin_edit_product&id=<?= $p['id'] ?>" class="btn btn-sm btn-warning">Edit</a>
            <a href="?page=admin_delete_product&id=<?= $p['id'] ?>" class="btn btn-sm btn-danger" onclick="return confirm('Are you sure?')">Delete</a>
          </td>
        </tr>
      <?php endforeach; ?>
    </tbody></table>
    <?php
}

elseif ($page === 'admin_add_product') {
    if (!is_admin()) redirect('?page=login');
    $cats = $pdo->query("SELECT * FROM categories ORDER BY name")->fetchAll();
    ?>
    <h2>Add New Product</h2>
    <form method="post" action="?page=admin_add_product">
      <div class="mb-3"><label>Product Name</label><input type="text" class="form-control" name="name" required></div>
      <div class="mb-3"><label>Description</label><textarea class="form-control" name="description"></textarea></div>
      <div class="mb-3"><label>Price</label><input type="number" step="0.01" class="form-control" name="price" required></div>
      <div class="mb-3"><label>Stock</label><input type="number" class="form-control" name="stock" required></div>
      <div class="mb-3"><label>Category</label><select class="form-select" name="category_id"><option value="">-- Select --</option><?php foreach ($cats as $c): ?><option value="<?= $c['id'] ?>"><?= htmlspecialchars($c['name']) ?></option><?php endforeach; ?></select></div>
      <button class="btn btn-primary">Add Product</button>
    </form>
    <?php
}

elseif ($page === 'admin_edit_product') {
    if (!is_admin()) redirect('?page=login');
    $id = (int)($_GET['id'] ?? 0); if (!$id) redirect('?page=admin_products');
    $stmt = $pdo->prepare("SELECT * FROM products WHERE id = ?"); $stmt->execute([$id]); $product = $stmt->fetch(); if (!$product) redirect('?page=admin_products');
    $cats = $pdo->query("SELECT * FROM categories ORDER BY name")->fetchAll();
    ?>
    <h2>Edit Product: <?= htmlspecialchars($product['name']) ?></h2>
    <form method="post" action="?page=admin_edit_product">
      <input type="hidden" name="id" value="<?= $product['id'] ?>">
      <div class="mb-3"><label>Name</label><input type="text" class="form-control" name="name" value="<?= htmlspecialchars($product['name']) ?>" required></div>
      <div class="mb-3"><label>Description</label><textarea class="form-control" name="description"><?= htmlspecialchars($product['description']) ?></textarea></div>
      <div class="mb-3"><label>Price</label><input type="number" step="0.01" class="form-control" name="price" value="<?= $product['price'] ?>" required></div>
      <div class="mb-3"><label>Stock</label><input type="number" class="form-control" name="stock" value="<?= $product['stock'] ?>" required></div>
      <div class="mb-3"><label>Category</label><select class="form-select" name="category_id"><option value=\"\">-- Select --</option><?php foreach ($cats as $c): ?><option value=\"<?= $c['id'] ?>\" <?= $product['category_id']==$c['id']?'selected':'' ?>><?= htmlspecialchars($c['name']) ?></option><?php endforeach; ?></select></div>
      <button class="btn btn-primary">Update Product</button>
    </form>
    <?php
}

elseif ($page === 'admin_delete_product') {
    if (!is_admin()) redirect('?page=login');
    $id = (int)($_GET['id'] ?? 0);
    if ($id) {
        try {
            $pdo->prepare("DELETE FROM cart WHERE product_id = ?")->execute([$id]);
            $pdo->prepare("DELETE FROM products WHERE id = ?")->execute([$id]);
        } catch (PDOException $e) {
            redirect('?page=admin_products&error=delete');
        }
    }
    redirect('?page=admin_products');
}

elseif ($page === 'admin_orders') {
    if (!is_admin()) redirect('?page=login');
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_status'])) {
        $order_id = (int)$_POST['order_id']; $status = $_POST['status'];
        if (in_array($status, ['Pending','Completed'])) $pdo->prepare("UPDATE orders SET status = ? WHERE id = ?")->execute([$status, $order_id]);
        redirect('?page=admin_orders');
    }
    $stmt = $pdo->query("SELECT o.*, u.username FROM orders o JOIN users u ON o.user_id = u.id ORDER BY o.created_at DESC");
    $orders = $stmt->fetchAll();
    ?>
    <h2>Manage Orders</h2>
    <table class="table table-bordered table-striped"><thead><tr><th>Order ID</th><th>Customer</th><th>Total</th><th>Status</th><th>Date</th><th>Action</th></tr></thead><tbody>
      <?php foreach ($orders as $order): ?>
        <tr>
          <td><?= $order['id'] ?></td>
          <td><?= htmlspecialchars($order['username']) ?></td>
          <td>₹<?= $order['total'] ?></td>
          <td><?= htmlspecialchars($order['status']) ?></td>
          <td><?= $order['created_at'] ?></td>
          <td>
            <form method="post" class="d-flex">
              <input type="hidden" name="order_id" value="<?= $order['id'] ?>">
              <select name="status" class="form-select form-select-sm" style="width:150px;"><option value="Pending" <?= $order['status']=='Pending'?'selected':'' ?>>Pending</option><option value="Completed" <?= $order['status']=='Completed'?'selected':'' ?>>Completed</option></select>
              <button name="update_status" class="btn btn-sm btn-primary ms-2">Update</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
    </tbody></table>
    <?php
}

else {
    redirect('?page=home');
}

render_footer();
