<?php
// Runs inside a grocy-next container against its migrated /config/data/grocy.db.
// Changing a product's stock QU must rescale every amount stored in that unit, and
// must be refused (not silently kept at factor 1.0) when no old => new conversion exists.

$db = new PDO('sqlite:/config/data/grocy.db');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('PRAGMA foreign_keys = ON');
$failures = 0;

function q(PDO $db, string $sql, array $args = []): PDOStatement
{
	$st = $db->prepare($sql);
	$st->execute($args);
	return $st;
}

function check(bool $ok, string $label): void
{
	global $failures;
	echo ($ok ? 'ok   ' : 'FAIL ') . $label . PHP_EOL;
	if (!$ok)
	{
		$failures++;
	}
}

function near($a, float $b): bool
{
	return abs((float) $a - $b) < 1e-9;
}

$qu = [];
foreach (['G', 'KG', 'UD', 'ML', 'L', 'TBSP'] as $name)
{
	q($db, 'INSERT INTO quantity_units (name, name_plural) VALUES (?, ?)', ["test$name", "test$name"]);
	$qu[$name] = (int) $db->lastInsertId();
}
function conversion(PDO $db, int $from, int $to, float $factor, ?int $productId = null): void
{
	q($db, 'INSERT INTO quantity_unit_conversions (from_qu_id, to_qu_id, factor, product_id) VALUES (?, ?, ?, ?)', [$from, $to, $factor, $productId]);
}
conversion($db, $qu['KG'], $qu['G'], 1000);
conversion($db, $qu['L'], $qu['ML'], 1000);
conversion($db, $qu['TBSP'], $qu['ML'], 15);

$locationId = (int) $db->query('SELECT id FROM locations LIMIT 1')->fetchColumn();
q($db, "INSERT INTO recipes (name, base_servings, desired_servings) VALUES ('qu stock change', 4, 4)");
$recipeId = (int) $db->lastInsertId();
q($db, "INSERT INTO chores (name, period_type, consume_product_on_execution) VALUES ('qu stock change', 'manually', 1)");
$choreId = (int) $db->lastInsertId();

$n = 0;
function product(PDO $db, int $quId): int
{
	global $locationId, $n;
	$n++;
	q($db, 'INSERT INTO products (name, location_id, qu_id_stock, qu_id_purchase, qu_id_consume, qu_id_price) VALUES (?, ?, ?, ?, ?, ?)', ["qu stock change $n", $locationId, $quId, $quId, $quId, $quId]);
	return (int) $db->lastInsertId();
}
function ingredient(PDO $db, int $productId, float $amount, int $quId, int $onlyCheck = 0): int
{
	global $recipeId;
	q($db, 'INSERT INTO recipes_pos (recipe_id, product_id, amount, qu_id, only_check_single_unit_in_stock) VALUES (?, ?, ?, ?, ?)', [$recipeId, $productId, $amount, $quId, $onlyCheck]);
	return (int) $db->lastInsertId();
}
function amountOf(PDO $db, string $table, int $id, string $column = 'amount')
{
	return q($db, "SELECT $column FROM $table WHERE id = ?", [$id])->fetchColumn();
}
// Returns null when the change went through, else the database error.
function changeStockQu(PDO $db, int $productId, int $quId): ?string
{
	try
	{
		q($db, 'UPDATE products SET qu_id_stock = ? WHERE id = ?', [$quId, $productId]);
		return null;
	}
	catch (PDOException $e)
	{
		return $e->getMessage();
	}
}
function stockQuOf(PDO $db, int $productId): int
{
	return (int) q($db, 'SELECT qu_id_stock FROM products WHERE id = ?', [$productId])->fetchColumn();
}

// Converts when a conversion exists.
$p = product($db, $qu['G']);
$row = ingredient($db, $p, 500, $qu['G']);
check(changeStockQu($db, $p, $qu['KG']) === null, 'G -> KG with a default conversion is allowed');
check(near(amountOf($db, 'recipes_pos', $row), 0.5), '500 g ingredient becomes 0.5 kg');

$p = product($db, $qu['ML']);
$row = ingredient($db, $p, 30, $qu['TBSP']);
check(changeStockQu($db, $p, $qu['L']) === null, 'ML -> L with an ingredient shown in tablespoons is allowed');
check(near(amountOf($db, 'recipes_pos', $row), 0.03), '2 tbsp (30 ml) ingredient becomes 0.03 l');

$p = product($db, $qu['UD']);
$row = ingredient($db, $p, 2, $qu['UD']);
conversion($db, $qu['UD'], $qu['KG'], 0.2, $p);
check(changeStockQu($db, $p, $qu['KG']) === null, 'UD -> KG with a product conversion added first is allowed');
check(near(amountOf($db, 'recipes_pos', $row), 0.4), '2 pieces ingredient becomes 0.4 kg');

// Refused without a conversion whenever an amount references the product.
$p = product($db, $qu['UD']);
$row = ingredient($db, $p, 2, $qu['UD']);
$error = changeStockQu($db, $p, $qu['KG']);
check($error !== null && str_contains($error, 'qu_id_stock can only be changed'), 'recipe ingredient without conversion: refused');
check(stockQuOf($db, $p) === $qu['UD'] && near(amountOf($db, 'recipes_pos', $row), 2), 'recipe ingredient without conversion: product and amount unchanged');

$p = product($db, $qu['UD']);
q($db, 'INSERT INTO shopping_list (product_id, amount, qu_id, shopping_list_id) VALUES (?, 3, ?, 1)', [$p, $qu['UD']]);
$row = (int) $db->lastInsertId();
check(changeStockQu($db, $p, $qu['KG']) !== null, 'shopping list row without conversion: refused');
check(near(amountOf($db, 'shopping_list', $row), 3), 'shopping list row without conversion: amount unchanged');

$p = product($db, $qu['UD']);
q($db, "INSERT INTO meal_plan (day, type, product_id, product_amount, product_qu_id) VALUES (date('now'), 'product', ?, 3, ?)", [$p, $qu['UD']]);
$row = (int) $db->lastInsertId();
check(changeStockQu($db, $p, $qu['KG']) !== null, 'meal plan product without conversion: refused');
check(near(amountOf($db, 'meal_plan', $row, 'product_amount'), 3), 'meal plan product without conversion: amount unchanged');

$p = product($db, $qu['UD']);
q($db, 'UPDATE chores SET product_id = ?, product_amount = 3 WHERE id = ?', [$p, $choreId]);
check(changeStockQu($db, $p, $qu['KG']) !== null, 'chore product without conversion: refused');
q($db, 'UPDATE chores SET product_id = NULL, product_amount = NULL WHERE id = ?', [$choreId]);

$p = product($db, $qu['UD']);
q($db, "INSERT INTO stock_log (product_id, amount, transaction_type, stock_id, user_id) VALUES (?, 1, 'purchase', 'qu-stock-change', 1)", [$p]);
check(changeStockQu($db, $p, $qu['KG']) !== null, 'product once in stock without conversion: refused');

// Allowed when nothing stores an amount in the old unit.
$p = product($db, $qu['UD']);
check(changeStockQu($db, $p, $qu['KG']) === null, 'unreferenced product without conversion: allowed');

$p = product($db, $qu['UD']);
ingredient($db, $p, 1, $qu['UD'], 1);
check(changeStockQu($db, $p, $qu['KG']) === null, 'only-check-single-unit ingredient without conversion: allowed');

echo $failures === 0 ? 'all passed' . PHP_EOL : "$failures failed" . PHP_EOL;
exit($failures === 0 ? 0 : 1);
