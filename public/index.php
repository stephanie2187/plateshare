<?php

// Session security
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');

$isHttps = !empty($_SERVER['HTTPS'])
    && $_SERVER['HTTPS'] !== 'off';

session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => $isHttps,
    'httponly' => true,
    'samesite' => 'Lax'
]);

session_start();
require __DIR__ . '/../src/plateshare-db.php';
require __DIR__ . '/../src/app-db.php';

function h($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function url($page, $title = '') {
    return '?' . http_build_query(['page' => $page] + ($title !== '' ? ['title' => $title] : []));
}

// Redirect
function go($page, $title = '') {
    header('Location: ' . url($page, $title));
    exit;
}

function token() {
    return '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">';
}

function action($name, $title = '') {
    return token()
        . '<input type="hidden" name="action" value="' . h($name) . '">'
        . '<input type="hidden" name="title" value="' . h($title) . '">';
}

// Init request + session state
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
$user = $_SESSION['user'] ?? '';
$page = $_GET['page'] ?? 'feed';
$title = $_GET['title'] ?? '';
$error = '';
$ready = true;

// Connect
try {
    require __DIR__ . '/../src/connect-db.php';
} catch (Throwable $e) {
    error_log($e->getMessage());
    $ready = false;
    $error = 'Database unavailable. Check your configuration, PHP MySQL driver and UVA network access.';
}

// Handle POST requests before any HTML
if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) {
            throw new DomainException('Invalid request. Refresh and try again.');
        }

        $actionName = $_POST['action'] ?? '';
        $recipeTitle = $_POST['title'] ?? '';

        // Auth doesn't require existing session
        if ($actionName === 'login') {
            $account = getUserByUsername(trim($_POST['username'] ?? ''));
            if (!$account || !password_verify($_POST['password'] ?? '', $account['password'])) {
                throw new DomainException('Invalid login. Existing seed accounts need password migration.');
            }
            session_regenerate_id(true);
            $_SESSION['user'] = $account['username'];
            go('feed');
        }

        if ($actionName === 'register') {
            $username = trim($_POST['username'] ?? '');
            $password = $_POST['password'] ?? '';
            $name = trim($_POST['name'] ?? '');
            $email = trim($_POST['email'] ?? '');
            if (
                !preg_match('/^[A-Za-z0-9_]{1,40}$/', $username) ||
                strlen($password) < 8 || strlen($password) > 72 ||
                !$name || !filter_var($email, FILTER_VALIDATE_EMAIL)
            ) {
                throw new DomainException('Enter valid account details and a password of 8–72 bytes.');
            }
            createUser($username, password_hash($password, PASSWORD_DEFAULT), $name, null, $email);
            session_regenerate_id(true);
            $_SESSION['user'] = $username;
            go('feed');
        }


        if (!$user) {
            throw new DomainException('Sign in first.');
        }
        switch ($actionName) {
            case 'logout':
                $_SESSION = [];
                session_destroy();
                go('login');

            case 'import':
                if (!isset($_FILES['csv']) || $_FILES['csv']['error'] !== UPLOAD_ERR_OK || $_FILES['csv']['size'] > 1000000) {
                    throw new DomainException('Choose a CSV file under 1 MB.');
                }
                $file = fopen($_FILES['csv']['tmp_name'], 'r');
                $columns = fgetcsv($file, 0, ',', '"', '');
                $expected = ['recipeTitle', 'recipeText', 'difficultyLevel', 'prepTime', 'photo', 'ingredients', 'cuisine', 'meal', 'keyword'];
                if ($columns !== $expected) {
                    fclose($file);
                    throw new DomainException('CSV header must match the exported template.');
                }
                $count = 0;
                try {
                    while (($line = fgetcsv($file, 0, ',', '"', '')) !== false) {
                        if (count($line) !== count($columns)) {
                            throw new DomainException('Invalid CSV row.');
                        }
                        saveRecipeForm(array_combine($columns, $line), $user);
                        $count++;
                    }
                } catch (Throwable $e) {
                    error_log($e->getMessage());
                    throw new DomainException('Import stopped after ' . $count . ' successful recipes. Check the next row for invalid or duplicate data.');
                } finally {
                    fclose($file);
                }
                go('mine');

            case 'create':
                $recipeTitle = saveRecipeForm($_POST, $user, false, $_FILES['photoFile'] ?? null);
                go('mine');

            case 'edit':
                if ($recipeTitle !== ($_POST['recipeTitle'] ?? '')) {
                    throw new DomainException('Recipe title cannot change.');
                }
                $recipeTitle = saveRecipeForm($_POST, $user, true, $_FILES['photoFile'] ?? null);
                go('mine');

            case 'delete':
                owner($recipeTitle, $user);
                deleteRecipe($recipeTitle, $user);
                go('mine');

            case 'save':
                addSave($user, $recipeTitle);
                go('detail', $recipeTitle);

            case 'unsave':
                deleteSave($user, $recipeTitle);
                go('detail', $recipeTitle);

            case 'review':
                $rating = filter_var($_POST['rating'] ?? '', FILTER_VALIDATE_INT);
                if ($rating === false || $rating < 1 || $rating > 5) {
                    throw new DomainException('Choose a rating from 1 to 5.');
                }
                $text = trim($_POST['reviewText'] ?? '');
                // New review or update user's existing review
                change(
                    'INSERT INTO Review (username, recipeTitle, rating, reviewText)
                     VALUES (?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE rating = ?, reviewText = ?',
                    [$user, $recipeTitle, $rating, $text, $rating, $text]
                );
                go('detail', $recipeTitle);

            case 'deleteReview':
                deleteReview($user, $recipeTitle);
                go('detail', $recipeTitle);

            case 'friend':
            case 'unfriend':
                $other = getUserByUsername(trim($_POST['other'] ?? ''));
                if (!$other || strcasecmp($other['username'], $user) === 0) {
                    throw new DomainException('Choose another existing user.');
                }
                // Store friendship in db username order
                $pair = rows('SELECT username FROM User WHERE username IN (?,?) ORDER BY username', [$user, $other['username']]);
                if (count($pair) !== 2) {
                    throw new DomainException('Invalid friend.');
                }
                [$firstUser, $secondUser] = array_column($pair, 'username');
                if ($actionName === 'friend') {
                    addFriend($firstUser, $secondUser);
                } else {
                    deleteFriend($firstUser, $secondUser);
                }
                go('friends');

            default:
                throw new DomainException('Unknown action.');
        }
    } catch (DomainException $e) {
        $error = $e->getMessage();
    } catch (Throwable $e) {
        error_log($e->getMessage());
        $error = 'Could not complete that operation. Check for duplicate values or contact your team.';
    }
}

// Export CSV of current user's recipes
if ($ready && $user && $page === 'export') {
    try {
        $data = [];
        foreach (feed($user, 'mine', []) as $item) {
            $recipeTitle = $item['recipeTitle'];
            $ingredientLines = array_map(
                fn($ingredient) => $ingredient['ingredientName'] . ' | ' . $ingredient['amount'],
                getIngredientsByRecipe($recipeTitle)
            );

            $data[] = [
                $recipeTitle,
                $item['recipeText'],
                $item['difficultyLevel'],
                $item['prepTime'],
                $item['photo'],
                implode("\n", $ingredientLines),
                implode(', ', tags($recipeTitle, 'RecipeCuisine', 'cuisine')),
                implode(', ', tags($recipeTitle, 'RecipeMealCategory', 'mealCategory')),
                implode(', ', tags($recipeTitle, 'RecipeKeyword', 'keyword'))
            ];
        }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="plateshare-recipes.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['recipeTitle', 'recipeText', 'difficultyLevel', 'prepTime', 'photo', 'ingredients', 'cuisine', 'meal', 'keyword'], ',', '"', '');
        foreach ($data as $line) {
            fputcsv($out, $line, ',', '"', '');
        }
        fclose($out);
        exit;
    } catch (Throwable $e) {
        error_log($e->getMessage());
        $error = 'Export failed.';
        $page = 'mine';
    }
}

if (!$user && !in_array($page, ['login', 'register'])) {
    $page = 'login';
}
if ($user && in_array($page, ['login', 'register'])) {
    $page = 'feed';
}

$recipes = [];
$recipe = null;
$ingredients = [];
$reviews = [];
$friends = [];
$saved = false;
$mineReview = null;
$cuisine = [];
$meal = [];
$keyword = [];
if ($ready && $user) {
    try {
        if (in_array($page, ['feed', 'mine', 'saved'])) {
            $recipes = feed($user, $page, $_GET);
        }
        if (in_array($page, ['detail', 'edit'])) {
            $recipe = $page === 'edit' ? owner($title, $user) : getRecipeByTitle($title);
            if (!$recipe) {
                throw new DomainException('Recipe not found.');
            }
            $ingredients = getIngredientsByRecipe($title);
            $cuisine = tags($title, 'RecipeCuisine', 'cuisine');
            $meal = tags($title, 'RecipeMealCategory', 'mealCategory');
            $keyword = tags($title, 'RecipeKeyword', 'keyword');
            if ($page === 'detail') {
                // Count recipe view at most once/session
                if ($_SERVER['REQUEST_METHOD'] === 'GET' && !isset($_SESSION['seen'][$title])) {
                    change('UPDATE Recipe SET clicks=clicks+1 WHERE recipeTitle=?', [$title]);
                    $_SESSION['seen'][$title] = true;
                    $recipe['clicks']++;
                }
                $reviews = getReviewsByRecipe($title);
                foreach ($reviews as $review) {
                    if ($review['username'] === $user) {
                        $mineReview = $review;
                    }
                }
                $saved = (bool) rows('SELECT 1 FROM Saves WHERE username=? AND recipeTitle=?', [$user, $title]);
            }
        }
        if ($page === 'friends') {
            $friends = rows(
                'SELECT u.username, u.name
                 FROM User u
                 JOIN FriendsWith f
                     ON (f.username1 = ? AND f.username2 = u.username)
                     OR (f.username2 = ? AND f.username1 = u.username)
                 ORDER BY u.username',
                [$user, $user]
            );
        }
    } catch (DomainException $e) {
        $error = $e->getMessage();
    } catch (Throwable $e) {
        error_log($e->getMessage());
        $error = 'Unable to retrieve data.';
    }
}

// Photo (or a fallback)
function photo($recipe) {
    $photoValue = $recipe['photo'] ?? '';
    $fallback = '<div class="placeholder">✳ <span>From the PlateShare kitchen</span></div>';

    if ($photoValue === '') {
        return $fallback;
    }

    try {
        validatePhotoValue($photoValue);
    } catch (DomainException $e) {
        return $fallback;
    }

    return '<img class="cover" src="' . h($photoValue) . '" alt="' .
        h($recipe['recipeTitle']) . '" onerror="this.style.display=\'none\';this.nextElementSibling.style.display=\'\'">' .
        '<div class="placeholder" style="display:none">✳ <span>From the PlateShare kitchen</span></div>';
}

?>

<!doctype html>
<html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>PlateShare</title>
        <link rel="stylesheet" href="style.css">
    </head>
    <body>
        <header>
            <nav>
                <a class="brand" href="?page=feed">◉ PlateShare</a>
                <?php if ($user): ?>
                    <div class="links">
                        <a href="?page=feed">Discover</a>
                        <a href="?page=mine">My recipes</a>
                        <a href="?page=saved">Saved</a>
                        <a href="?page=friends">Friends</a>
                        <a class="button" href="?page=create">+ Create recipe</a>
                    </div>
                    <form method="post" class="inline">
                        <?= action('logout') ?><span>@<?= h($user) ?></span>
                        <button class="secondary">Sign out</button>
                    </form>
                <?php endif; ?>
            </nav>
        </header>
        <main>
            <?php if ($error): ?>
                <div role="alert" class="error">
                    <?= h($error) ?>
                </div>
            <?php endif; ?>
            <?php if (!$user): ?>
                <!-- Authentication screen -->
                <section class="welcome">
                    <div>
                        <p class="eyebrow">THE SOCIAL KITCHEN</p>
                        <h1>Discover. Cook.<br>Share.</h1>
                        <p>Find your next favorite dish, share your own recipes and cook together.</p>
                    </div>
                    <form method="post" class="panel stack">
                        <?= action($page === 'register' ? 'register' : 'login') ?>
                        <h2><?= $page === 'register' ? 'Create your account' : 'Welcome back' ?></h2>
                        <label>
                            Username
                            <input name="username" required maxlength="40" autocomplete="username">
                        </label>
                        <?php if ($page === 'register'): ?>
                            <label>
                                Name
                                <input name="name" required maxlength="100">
                            </label>
                            <label>
                                Email
                                <input name="email" type="email" required maxlength="150">
                            </label>
                        <?php endif; ?>
                        <label>
                            Password
                            <input name="password" type="password" required autocomplete="<?= $page === 'register' ? 'new-password' : 'current-password' ?>">
                        </label>
                        <button <?= $ready ? '' : 'disabled' ?>><?= $page === 'register' ? 'Create account' : 'Sign in' ?></button>
                        <a href="?page=<?= $page === 'register' ? 'login' : 'register' ?>"><?= $page === 'register' ? 'Already have an account? Sign in' : 'New to PlateShare? Create an account' ?></a>
                    </form>
                </section>
            <?php elseif (in_array($page, ['feed', 'mine', 'saved'])): ?>
                <!-- Recipe feed and personal collections -->
                <p class="eyebrow">YOUR RECIPE COMMUNITY</p>
                <h1><?= h(['feed' => 'Find your next favorite dish', 'mine' => 'My recipes', 'saved' => 'Saved recipes'][$page]) ?></h1>
                <p class="muted">Discover something delicious, or return to an old favorite.</p>
                <form method="get" class="panel filters">
                    <input type="hidden" name="page" value="<?= h($page) ?>">
                    <?php foreach (['q' => 'Recipe title', 'keyword' => 'Keyword', 'ingredient' => 'Ingredient', 'cuisine' => 'Cuisine', 'meal' => 'Meal category'] as $key => $label): ?>
                        <label>
                            <?= h($label) ?>
                            <input name="<?= $key ?>" value="<?= h($_GET[$key] ?? '') ?>" placeholder="Any">
                        </label>
                    <?php endforeach; ?>
                    <label>
                        Difficulty
                        <select name="difficulty">
                            <option value="">Any</option>
                            <?php foreach (['Easy', 'Medium', 'Hard'] as $value): ?>
                                <option <?= ($_GET['difficulty'] ?? '') === $value ? 'selected' : '' ?>><?= $value ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>
                        Sort
                        <select name="sort">
                            <option value="trending">Trending</option>
                            <option value="title" <?= ($_GET['sort'] ?? '') === 'title' ? 'selected' : '' ?>>Title A–Z</option>
                        </select>
                    </label>
                    <button>Search</button>
                    <a href="<?= url($page) ?>">Reset</a>
                </form>
                <?php if ($page === 'mine'): ?>
                    <details class="panel">
                        <summary>Import / export CSV</summary>
                        <p>Export your own recipes for the CSV format. Imports create new recipes; titles must be unique. Open untrusted CSVs as text, not spreadsheet formulas.</p>
                        <a class="button secondary" href="?page=export">Export my recipes / template</a>
                        <form method="post" enctype="multipart/form-data" class="stack">
                            <?= action('import') ?>
                            <label>
                                Recipe CSV
                                <input type="file" name="csv" accept=".csv,text/csv" required>
                            </label>
                            <button>Import recipes</button>
                        </form>
                    </details>
                <?php endif; ?>
                <div class="sectionhead">
                    <h2><?= $page === 'feed' ? 'Explore recipes' : 'Your collection' ?></h2>
                    <span class="muted"><?= count($recipes) ?> recipes</span>
                </div>
                <div class="grid">
                    <?php foreach ($recipes as $item): ?>
                        <article class="recipe">
                            <?= photo($item) ?>
                            <div class="body">
                                <p class="eyebrow">By <?= h($item['username']) ?></p>
                                <h3><?= h($item['recipeTitle']) ?></h3>
                                <p class="muted"><?= h($item['prepTime']) ?> min · <?= h($item['difficultyLevel']) ?> · <?= h($item['clicks']) ?> views</p>
                                <a class="button" href="<?= h(url('detail', $item['recipeTitle'])) ?>">View recipe</a>
                                <?php if ($item['username'] === $user): ?>
                                    <a class="button secondary" href="<?= h(url('edit', $item['recipeTitle'])) ?>">Edit</a>
                                <?php endif; ?>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
                <?php if (!$recipes): ?>
                    <p class="panel">No recipes found. Try another search or create a recipe.</p>
                <?php endif; ?>
            <?php elseif ($page === 'create' || ($page === 'edit' && $recipe)): ?>
                <!-- Create and edit recipe form -->
                 <?php
                // Keep submitted values when save fails so you don't have to retype everything
                $oldInput = [];

                if (
                    $error !== '' &&
                    $_SERVER['REQUEST_METHOD'] === 'POST' &&
                    ($_POST['action'] ?? '') === $page
                ) {
                    $oldInput = $_POST;
                }
                ?>
                <h1><?= $page === 'edit' ? 'Edit recipe' : 'Create a recipe' ?></h1>
                <p class="muted">Share something delicious with the community.</p>
                <form method="post" enctype="multipart/form-data" class="panel stack editor">
                    <?= action($page === 'edit' ? 'edit' : 'create', $title) ?>
                    <label>
                        Recipe title
                        <input name="recipeTitle" required maxlength="150" value="<?= h($oldInput['recipeTitle'] ?? $recipe['recipeTitle'] ?? '') ?>" <?= $page === 'edit' ? 'readonly' : '' ?>>
                    </label>
                    <div class="two">
                        <label>
                            Difficulty
                            <select name="difficultyLevel">
                                <?php foreach (['Easy', 'Medium', 'Hard'] as $value): ?>
                                    <option <?= ($oldInput['difficultyLevel'] ?? $recipe['difficultyLevel'] ?? '') === $value ? 'selected' : '' ?>>
                                        <?= $value ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label>
                            Prep time (minutes)
                            <input type="number"
                                name="prepTime"
                                min="0"
                                required
                                value="<?= h($oldInput['prepTime'] ?? $recipe['prepTime'] ?? '') ?>">
                        </label>
                    </div>
                    <label>
                        Upload a photo (optional, JPG/PNG/WebP)
                        <input type="file" name="photoFile" accept="image/jpeg,image/png,image/webp">
                    </label>
                    <label>
                        Or enter a direct image URL (optional)
                        <?php $existingPhoto = $recipe['photo'] ?? ''; ?>
                        <input type="url" name="photo" maxlength="255"
                               value="<?= h(str_starts_with($existingPhoto, 'data:image/') ? '' : $existingPhoto) ?>">
                    </label>
                    <?php if ($page === 'edit' && $existingPhoto !== ''): ?>
                        <?= photo($recipe) ?>
                        <label>
                            <input type="checkbox" name="removePhoto" value="1">
                            Remove current photo
                        </label>
                    <?php endif; ?>
                    <div class="two">
                        <?php foreach (['cuisine' => $cuisine, 'meal' => $meal, 'keyword' => $keyword] as $key => $values): ?>
                            <label>
                                <?= ucfirst($key) ?> (comma separated)

                                <input name="<?= $key ?>"
                                    value="<?= h($oldInput[$key] ?? implode(', ', $values)) ?>">
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <label>
                        Ingredients — one per line, name | amount

                        <textarea name="ingredients"
                                rows="6"
                                required
                                placeholder="flour | 2 cups&#10;eggs | 2"><?= h($oldInput['ingredients'] ?? implode("\n", array_map(fn($i) => $i['ingredientName'] . ' | ' . $i['amount'], $ingredients))) ?></textarea>
                    </label>
                    <label>
                        Instructions

                        <textarea name="recipeText"
                                rows="8"
                                required><?= h($oldInput['recipeText'] ?? $recipe['recipeText'] ?? '') ?></textarea>
                    </label>
                    <button>Save recipe</button>
                    <a href="?page=mine">Cancel</a>
                </form>
                <?php if ($page === 'edit'): ?>
                    <form method="post" class="editor" onsubmit="return confirm('Delete this recipe and its associated data?')">
                        <?= action('delete', $title) ?>
                        <button class="danger">Delete recipe</button>
                    </form>
                <?php endif; ?>
            <?php elseif ($page === 'detail' && $recipe): ?>
                <!-- Recipe details and reviews -->
                <a href="?page=feed">← Discover recipes</a>
                <div class="detailhead">
                    <?= photo($recipe) ?>
                    <div>
                        <p class="eyebrow">By <?= h($recipe['username']) ?></p>
                        <h1><?= h($title) ?></h1>
                        <p><?= h($recipe['difficultyLevel']) ?> · <?= h($recipe['prepTime']) ?> min · <?= h($recipe['clicks']) ?> views</p>
                        <p><?= h(implode(' · ', array_merge($cuisine, $meal, $keyword))) ?></p>
                        <form method="post" class="inline">
                            <?= action($saved ? 'unsave' : 'save', $title) ?>
                            <button><?= $saved ? 'Remove from saved' : '♡ Save recipe' ?></button>
                        </form>
                        <?php if ($recipe['username'] === $user): ?>
                            <a class="button secondary" href="<?= h(url('edit', $title)) ?>">Edit recipe</a>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="two">
                    <section class="panel">
                        <h2>Ingredients</h2>
                        <?php foreach ($ingredients as $i): ?>
                            <p><?= h($i['amount']) ?> — <?= h($i['ingredientName']) ?></p>
                        <?php endforeach; ?>
                    </section>
                    <section class="panel">
                        <h2>Instructions</h2>
                        <p class="instructions"><?= h($recipe['recipeText']) ?></p>
                    </section>
                </div>
                <section class="panel">
                    <h2>Reviews (<?= count($reviews) ?>)</h2>
                    <?php foreach ($reviews as $review): ?>
                        <p><strong><?= h($review['username']) ?></strong> · <?= h($review['rating']) ?>/5</p>
                        <p><?= h($review['reviewText']) ?></p>
                        <hr>
                    <?php endforeach; ?>
                    <form method="post" class="stack">
                        <?= action('review', $title) ?>
                        <h3><?= $mineReview ? 'Update your review' : 'Write a review' ?></h3>
                        <label>
                            Rating
                            <select name="rating">
                                <?php for ($i = 5; $i >= 1; $i--): ?>
                                    <option <?= ($mineReview['rating'] ?? 5) == $i ? 'selected' : '' ?>><?= $i ?></option>
                                <?php endfor; ?>
                            </select>
                        </label>
                        <label>
                            Your review
                            <textarea name="reviewText"><?= h($mineReview['reviewText'] ?? '') ?></textarea>
                        </label>
                        <button>Save review</button>
                    </form>
                    <?php if ($mineReview): ?>
                        <form method="post">
                            <?= action('deleteReview', $title) ?>
                            <button class="danger">Delete my review</button>
                        </form>
                    <?php endif; ?>
                </section>
            <?php elseif ($page === 'friends'): ?>
                <!-- Friends list -->
                <h1>Friends</h1>
                <form method="post" class="panel stack">
                    <?= action('friend') ?>
                    <label>
                        Friend's username
                        <input name="other" required>
                    </label>
                    <button>Add friend</button>
                </form>
                <section class="panel">
                    <h2>Your friends</h2>
                    <?php foreach ($friends as $friend): ?>
                        <div class="sectionhead">
                            <span><?= h($friend['name']) ?> (@<?= h($friend['username']) ?>)</span>
                            <form method="post">
                                <?= action('unfriend') ?>
                                <input type="hidden" name="other" value="<?= h($friend['username']) ?>">
                                <button class="secondary">Remove</button>
                            </form>
                        </div>
                    <?php endforeach; ?>
                    <?php if (!$friends): ?>
                        <p>No friends yet.</p>
                    <?php endif; ?>
                </section>
            <?php else: ?>
                <p>Page unavailable.</p>
            <?php endif; ?>
        </main>
        <footer>
            PlateShare · Cook something good.
        </footer>
    </body>
</html>
