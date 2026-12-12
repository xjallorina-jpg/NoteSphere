<?php
session_name('NOTESPHERESESSID');
session_start();
include('../includes/db_config.php');
require_once __DIR__ . '/../includes/points.php';

if (!isset($_SESSION['user_id']) || !isset($_GET['id'])) {
    header("Location: view_notes.php");
    exit();
}

$note_id = $_GET['id'];
$user_id = $_SESSION['user_id'];

// 1. I-fetch ang existing rating kung meron na
$stmt = $conn->prepare("SELECT rating FROM note_ratings WHERE note_id = ? AND user_id = ?");
$stmt->execute([$note_id, $user_id]);
$existing_rating = $stmt->fetchColumn(); // Magbabalik ng 1-5 o false

// 2. Pag-process ng submission
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $rating = (int) ($_POST['rating'] ?? 0);

    if ($rating < 1 || $rating > 5) {
        header("Location: view_notes.php");
        exit();
    }

    ns_points_ensure_schema($conn);

    $noteStmt = $conn->prepare("SELECT user_id, title FROM notes WHERE id = ? LIMIT 1");
    $noteStmt->execute([$note_id]);
    $note = $noteStmt->fetch(PDO::FETCH_ASSOC);

    $stmt = $conn->prepare("INSERT INTO note_ratings (note_id, user_id, rating) 
                            VALUES (?, ?, ?) 
                            ON DUPLICATE KEY UPDATE rating = ?");
    $stmt->execute([$note_id, $user_id, $rating, $rating]);

    // The uploader earns points once per rater. Updating a rating never
    // creates a second award (unique user + ref_key in points_history).
    if ($note) {
        $ownerId = (int) $note['user_id'];

        if ($ownerId !== $user_id) {
            $awarded = ns_points_award(
                $conn,
                $ownerId,
                ns_points_for_rating($rating),
                'Note rating: ' . $rating . ' stars',
                'note_rating',
                'note_rating:' . $note_id . ':' . $user_id
            );

            if ($awarded) {
                try {
                    $flag = $conn->prepare(
                        'UPDATE note_ratings
                         SET points_awarded = 1
                         WHERE note_id = ? AND user_id = ?'
                    );
                    $flag->execute([$note_id, $user_id]);
                } catch (Throwable $e) {
                    // The ledger already prevents duplicate awards.
                }

                $_SESSION['points_notice'] =
                    'The note owner earned ' . ns_points_for_rating($rating) . ' points for your rating.';
            }
        }
    }

    header("Location: view_notes.php");
    exit();
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="icon" type="image/png" href="../assets/icon-512-maskable.png?v=8">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Rate Note | NoteSphere</title>
    <link rel="manifest" href="../manifest.json">
    <meta name="theme-color" content="#0b0718">
    <style>
        body { background: #000; color: #fff; display: flex; justify-content: center; align-items: center; min-height: 100vh; font-family: 'Plus Jakarta Sans', sans-serif; padding: 16px; box-sizing: border-box; }
        .rate-card { background: #121212; padding: 40px; border-radius: 20px; text-align: center; border: 1px solid #333; width: 350px; max-width: 100%; box-sizing: border-box; }
        @media (max-width: 420px) { .rate-card { padding: 26px 20px; } }
        
        .star-rating-input { display: flex; flex-direction: row-reverse; justify-content: center; gap: 5px; margin: 20px 0; }
        .star-rating-input input { display: none; }
        
        .star-rating-input label { 
            font-size: 3rem; 
            color: #333; 
            cursor: pointer; 
            transition: 0.2s; 
        }
        
        /* Hover at Select effects */
        .star-rating-input label:hover,
        .star-rating-input label:hover ~ label,
        .star-rating-input input:checked ~ label {
            color: #a855f7;
        }
            /* iOS: keep form fields at 16px so Safari does not zoom on focus. */
        @supports (-webkit-touch-callout: none) {
            input,
            select,
            textarea {
                font-size: 16px;
            }
        }
</style>
    <link rel="stylesheet" href="../assets/dashboard-theme.css">
    <script src="../assets/dashboard-theme-head.js"></script>
    <link rel="stylesheet" href="../assets/back-button.css">
    <script src="../assets/display-settings-head.js"></script>
</head>
<body>
    <div class="rate-card">
        <h2><?php echo ($existing_rating) ? "Update your rating" : "Rate this Note"; ?></h2>
        <form method="POST">
            <div class="star-rating-input">
                <?php for($i=5; $i>=1; $i--): ?>
                    <input type="radio" name="rating" id="star<?php echo $i; ?>" value="<?php echo $i; ?>" 
                           <?php echo ($existing_rating == $i) ? 'checked' : ''; ?> required>
                    <label for="star<?php echo $i; ?>">★</label>
                <?php endfor; ?>
            </div>
            <button type="submit" style="width: 100%; padding: 12px; background: #a855f7; border:none; border-radius:10px; font-weight:800; cursor:pointer; color: #000;">
                <?php echo ($existing_rating) ? "Update Rating" : "Submit Rating"; ?>
            </button>
        </form>
        <a href="view_notes.php" class="back-btn" title="Back to Library" aria-label="Back to Library">Back to Library</a>
    </div>
    <script>
    // Awtomatikong basahin at i-apply ang tema sa bawat page pagka-load
    if (localStorage.getItem('notesphere_theme') === 'light') {
        document.body.classList.add('light-mode');
    }
</script>
    <script src="../assets/dashboard-theme-body.js" defer></script>

<?php include __DIR__ . '/student_guide.php'; ?>
</body>
</html>
