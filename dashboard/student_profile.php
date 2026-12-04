<?php
/**
 * NoteSphere - Student Profile
 */

require_once __DIR__ . '/../includes/db_config.php';

/** @var PDO $conn */

// =========================================================
// STUDENT SECURITY CHECK
// =========================================================
if (
    !isset($_SESSION['user_id']) ||
    !isset($_SESSION['role']) ||
    $_SESSION['role'] !== 'student'
) {
    header("Location: ../auth/login.php");
    exit();
}

$user_id = (int) $_SESSION['user_id'];

$success_msg = '';
$error_msg = '';


// =========================================================
// HELPER
// =========================================================
function h($value)
{
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES,
        'UTF-8'
    );
}


// =========================================================
// CHECK IF PROFILE_PIC COLUMN EXISTS
// =========================================================
$has_profile_pic = false;

try {

    $column_check = $conn->query("
        SHOW COLUMNS FROM users LIKE 'profile_pic'
    ");

    $has_profile_pic =
        $column_check->fetch(PDO::FETCH_ASSOC) !== false;

} catch (PDOException $e) {

    $has_profile_pic = false;
}


// =========================================================
// UPDATE PROFILE
// =========================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $full_name = trim($_POST['full_name'] ?? '');
    $email = trim($_POST['email'] ?? '');

    // ---------------------------------------------------------
    // BASIC VALIDATION
    // ---------------------------------------------------------
    if ($full_name === '') {

        $error_msg =
            "Please enter your full name.";

    } elseif ($email === '') {

        $error_msg =
            "Please enter your email address.";

    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {

        $error_msg =
            "Please enter a valid email address.";
    }


    // ---------------------------------------------------------
    // GET CURRENT PROFILE PICTURE
    // ---------------------------------------------------------
    $current_db_pic = null;

    if (
        empty($error_msg) &&
        $has_profile_pic
    ) {

        try {

            $stmt_old = $conn->prepare("
                SELECT profile_pic
                FROM users
                WHERE user_id = ?
                LIMIT 1
            ");

            $stmt_old->execute([
                $user_id
            ]);

            $current_db_pic =
                $stmt_old->fetchColumn();

        } catch (PDOException $e) {

            $current_db_pic = null;
        }
    }


    $profile_pic_db = null;


    // =========================================================
    // PROFILE PICTURE UPLOAD
    // =========================================================
    $cloudPic = ns_cloud_upload_from_request('profile_pic');

    if ($cloudPic === null) {
        $cloudPic = ns_cloud_upload_from_request('profile_pic_camera');
    }

    $localPic = $_FILES['profile_pic'] ?? null;
    $hasLocalPic = is_array($localPic)
        && (int) ($localPic['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;

    if (!$hasLocalPic) {
        $localPic = $_FILES['profile_pic_camera'] ?? null;
        $hasLocalPic = is_array($localPic)
            && (int) ($localPic['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
    }

    if (
        empty($error_msg) &&
        ($cloudPic !== null || $hasLocalPic)
    ) {

        // -----------------------------------------------------
        // PROFILE_PIC COLUMN CHECK
        // -----------------------------------------------------
        if (!$has_profile_pic) {

            $error_msg =
                "Your users table does not have a profile_pic column. Please add it first.";

        } else {

            $file_name = $cloudPic !== null
                ? (string) $cloudPic['name']
                : (string) ($localPic['name'] ?? '');

            $file_ext = strtolower(
                pathinfo(
                    $file_name,
                    PATHINFO_EXTENSION
                )
            );


            // -------------------------------------------------
            // ALLOWED IMAGE EXTENSIONS
            // -------------------------------------------------
            $allowed_extensions = [
                'jpg',
                'jpeg',
                'png',
                'webp',
                'gif',
                'bmp',
                'jfif',
                'heic'
            ];


            if (
                !in_array(
                    $file_ext,
                    $allowed_extensions,
                    true
                )
            ) {

                $error_msg =
                    "Please select a valid image file.";

            } elseif (
                $cloudPic === null &&
                (int) ($localPic['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
            ) {

                $error_msg =
                    "There was a problem uploading the image. Please try again.";

            } else {

                try {

                    $profile_pic_db = $cloudPic !== null
                        ? $cloudPic['path']
                        : ns_store_uploaded_file($localPic, 'profiles')['path'];


                    // -------------------------------------------------
                    // DELETE OLD PROFILE PICTURE
                    // -------------------------------------------------
                    if (
                        !empty($current_db_pic) &&
                        strpos(
                            $current_db_pic,
                            'http'
                        ) !== 0 &&
                        $current_db_pic !== 'profile'
                    ) {

                        ns_delete_stored_file($current_db_pic);
                    }

                } catch (Throwable $e) {

                    $error_msg = $e->getMessage();
                }
            }
        }
    }


    // =========================================================
    // SAVE PROFILE
    // =========================================================
    if (empty($error_msg)) {

        try {

            // -------------------------------------------------
            // WITH NEW PROFILE PICTURE
            // -------------------------------------------------
            if (
                $profile_pic_db !== null &&
                $has_profile_pic
            ) {

                $update_stmt = $conn->prepare("
                    UPDATE users
                    SET
                        full_name = ?,
                        email = ?,
                        profile_pic = ?
                    WHERE user_id = ?
                ");

                $update_stmt->execute([
                    $full_name,
                    $email,
                    $profile_pic_db,
                    $user_id
                ]);

            } else {

                // -------------------------------------------------
                // WITHOUT PROFILE PICTURE
                // -------------------------------------------------
                $update_stmt = $conn->prepare("
                    UPDATE users
                    SET
                        full_name = ?,
                        email = ?
                    WHERE user_id = ?
                ");

                $update_stmt->execute([
                    $full_name,
                    $email,
                    $user_id
                ]);
            }


            // -------------------------------------------------
            // UPDATE SESSION NAME
            // -------------------------------------------------
            $_SESSION['full_name'] =
                $full_name;


            // -------------------------------------------------
            // SUCCESS
            // -------------------------------------------------
            $_SESSION['success_msg'] =
                "Your profile has been successfully updated!";


            header(
                "Location: student_profile.php"
            );

            exit();

        } catch (PDOException $e) {

            $error_msg =
                "Unable to update your profile. Please try again.";
        }
    }
}


// =========================================================
// GET CURRENT USER
// =========================================================
try {

    if ($has_profile_pic) {

        $stmt = $conn->prepare("
            SELECT *
            FROM users
            WHERE user_id = ?
            LIMIT 1
        ");

    } else {

        $stmt = $conn->prepare("
            SELECT
                user_id,
                full_name,
                email
            FROM users
            WHERE user_id = ?
            LIMIT 1
        ");
    }


    $stmt->execute([
        $user_id
    ]);

    $user = $stmt->fetch(
        PDO::FETCH_ASSOC
    );

} catch (PDOException $e) {

    $user = false;

    $error_msg =
        "Unable to load your profile information.";
}


// =========================================================
// USER NOT FOUND
// =========================================================
if (!$user) {

    session_destroy();

    header(
        "Location: ../auth/login.php"
    );

    exit();
}


// =========================================================
// PROFILE PICTURE PATH
// =========================================================
$profile_pic = '';

if (
    $has_profile_pic &&
    isset($user['profile_pic']) &&
    !empty($user['profile_pic']) &&
    $user['profile_pic'] !== 'profile'
) {

    if (
        strpos(
            $user['profile_pic'],
            'http'
        ) === 0
    ) {

        $profile_pic =
            $user['profile_pic'];

    } else {

        $profile_pic =
            '../' .
            ltrim(
                $user['profile_pic'],
                '/'
            );
    }
}


// =========================================================
// PROFILE INITIAL
// =========================================================
$profile_initial = 'S';

if (!empty($user['full_name'])) {

    $profile_initial =
        mb_strtoupper(
            mb_substr(
                trim($user['full_name']),
                0,
                1
            )
        );
}

?>
<!DOCTYPE html>
<html lang="en">

<head>
    <link rel="icon" type="image/png" href="../assets/icon-512-maskable.png?v=8">

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>
        Edit Profile | NoteSphere
    </title>


    <!-- =====================================================
         THEME
         READS THE THEME SELECTED ON STUDENT HOME
    ====================================================== -->
    <script>
        (function () {

            const savedTheme =
                localStorage.getItem('notesphere_theme') ||
                localStorage.getItem('theme') ||
                'dark';

            document.documentElement.setAttribute(
                'data-theme',
                savedTheme
            );

        })();
    </script>


    <!-- =====================================================
         GOOGLE FONT
    ====================================================== -->
    <link
        href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap"
        rel="stylesheet"
    >


    <style>

        /* =====================================================
           RESET
        ====================================================== */

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
            font-family: 'Plus Jakarta Sans', sans-serif;
        }


        /* =====================================================
           DARK THEME - DEFAULT
        ====================================================== */

        :root {

            --neon: #39FF14;

            --neon-glow:
                rgba(57, 255, 20, 0.15);

            --bg-overlay:
                linear-gradient(
                    rgba(11, 11, 11, 0.75),
                    rgba(11, 11, 11, 0.85)
                );

            --card-bg:
                rgba(18, 18, 20, 0.92);

            --text:
                #f8fafc;

            --border-color:
                #27272a;

            --sub-text:
                #94a3b8;

            --input-bg:
                #09090b;

            --hover-bg:
                #1e1e24;

            --shadow:
                rgba(0, 0, 0, 0.35);
        }


        /* =====================================================
           LIGHT THEME
        ====================================================== */

        html[data-theme="light"] {

            --neon: #10b981;

            --neon-glow:
                rgba(16, 185, 129, 0.15);

           
            --card-bg:
                rgba(255, 255, 255, 0.92);

            --text:
                #000000;

            --border-color:
                #e2e8f0;

            --sub-text:
                #000102;

            --input-bg:
                #f8fafc;

            --hover-bg:
                #f1f5f9;

            
        }


        /* =====================================================
           HTML
        ====================================================== */

        html {
            background: #080808;
            min-height: 100%;
        }

        html[data-theme="light"] {
            background: #ffffff;
        }


        /* =====================================================
           BODY
        ====================================================== */

        body {

            background: transparent;

            color: var(--text);

            display: flex;

            justify-content: center;

            align-items: center;

            min-height: 100vh;

            padding: 20px;

            transition:
                color 0.3s ease;
        }


        /* =====================================================
           CONTAINER
        ====================================================== */

        .container {

            width: 100%;

            max-width: 500px;

            margin: auto;
        }


        /* =====================================================
           CARD
        ====================================================== */

        .card {

            background:
                var(--card-bg);

            backdrop-filter:
                blur(8px);

            -webkit-backdrop-filter:
                blur(8px);

            border:
                1px solid var(--border-color);

            border-radius:
                20px;

            padding:
                30px;

            box-shadow:
                0 12px 32px
                var(--shadow);

            transition:
                background-color 0.3s ease,
                border-color 0.3s ease,
                color 0.3s ease;
        }


        /* =====================================================
           HEADER
        ====================================================== */

        .header {

            display: flex;

            align-items: center;

            justify-content: space-between;

            margin-bottom: 25px;
        }


        .header h2 {

            font-size:
                1.15rem;

            font-weight:
                700;

            color:
                var(--text);

            display: flex;

            align-items: center;

            gap: 8px;
        }


        /* =====================================================
           CLOSE BUTTON
        ====================================================== */

        .close-btn-card {

            width:
                34px;

            height:
                34px;

            border-radius:
                50%;

            background:
                var(--hover-bg);

            border:
                1px solid var(--border-color);

            display: flex;

            align-items: center;

            justify-content: center;

            cursor: pointer;

            color:
                var(--sub-text);

            text-decoration:
                none;

            transition:
                all 0.2s ease;

            flex-shrink: 0;
        }


        .close-btn-card svg {

            width:
                16px;

            height:
                16px;

            stroke:
                currentColor;

            stroke-width:
                2.2;

            fill:
                none;

            stroke-linecap:
                round;

            stroke-linejoin:
                round;
        }


        .close-btn-card:hover {

            background:
                var(--border-color);

            color:
                var(--neon);

            border-color:
                var(--neon);
        }


        /* =====================================================
           AVATAR
        ====================================================== */

        .avatar-preview {

            display: flex;

            flex-direction: column;

            align-items: center;

            margin-bottom: 20px;
        }


        .avatar-preview img {

            width:
                90px;

            height:
                90px;

            border-radius:
                50%;

            object-fit:
                cover;

            border:
                2px solid var(--neon);

            margin-bottom:
                12px;

            background:
                var(--border-color);
        }


        .avatar-initials {

            width:
                90px;

            height:
                90px;

            border-radius:
                50%;

            background:
                var(--neon-glow);

            border:
                2px solid var(--neon);

            color:
                var(--neon);

            display: flex;

            align-items: center;

            justify-content: center;

            font-weight:
                800;

            font-size:
                2.2rem;

            margin-bottom:
                12px;
        }


        /* =====================================================
           FORM
        ====================================================== */

        .form-group {

            margin-bottom:
                15px;
        }


        .form-group label {

            display:
                block;

            font-size:
                0.85rem;

            font-weight:
                600;

            color:
                var(--sub-text);

            margin-bottom:
                6px;
        }


        .form-control {

            width:
                100%;

            padding:
                12px 14px;

            background:
                var(--input-bg);

            border:
                1px solid var(--border-color);

            color:
                var(--text);

            border-radius:
                12px;

            font-size:
                0.95rem;

            outline:
                none;

            transition:
                border-color 0.2s,
                background-color 0.3s,
                color 0.3s;
        }


        .form-control:focus {

            border-color:
                var(--neon);
        }


        /* =====================================================
           FILE INPUT
        ====================================================== */

        input[type="file"] {

            cursor:
                pointer;
        }


        input[type="file"]::file-selector-button {

            background:
                var(--hover-bg);

            color:
                var(--text);

            border:
                1px solid var(--border-color);

            border-radius:
                8px;

            padding:
                6px 10px;

            margin-right:
                8px;

            cursor:
                pointer;
        }


        input[type="file"]::file-selector-button:hover {

            border-color:
                var(--neon);
        }


        /* =====================================================
           SAVE BUTTON
        ====================================================== */

        .btn-save {

            background:
                var(--neon);

            color:
                #000;

            border:
                none;

            padding:
                12px;

            font-weight:
                800;

            border-radius:
                12px;

            cursor:
                pointer;

            width:
                100%;

            font-size:
                0.95rem;

            margin-top:
                10px;

            transition:
                opacity 0.2s,
                transform 0.2s;
        }


        .btn-save:hover {

            opacity:
                0.9;

            transform:
                scale(1.01);
        }


        /* =====================================================
           SUCCESS MESSAGE
        ====================================================== */

        .alert-success {

            background:
                rgba(16, 185, 129, 0.1);

            border:
                1px solid var(--neon);

            color:
                var(--neon);

            padding:
                10px;

            border-radius:
                10px;

            margin-bottom:
                15px;

            font-size:
                0.85rem;

            text-align:
                center;
        }


        /* =====================================================
           ERROR MESSAGE
        ====================================================== */

        .alert-error {

            background:
                rgba(255, 77, 77, 0.1);

            border:
                1px solid #ff4d4d;

            color:
                #ff4d4d;

            padding:
                10px;

            border-radius:
                10px;

            margin-bottom:
                15px;

            font-size:
                0.85rem;

            text-align:
                center;
        }


        /* =====================================================
           MOBILE
        ====================================================== */

        @media (max-width: 520px) {

            body {

                padding:
                    12px;
            }

            .card {

                padding:
                    22px;

                border-radius:
                    17px;
            }

            .header h2 {

                font-size:
                    1rem;
            }

            .avatar-preview img,
            .avatar-initials {

                width:
                    80px;

                height:
                    80px;
            }

            .avatar-initials {

                font-size:
                    1.9rem;
            }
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

    <style>
        /* Profile — same look as the rest of the dashboard */
        .pf-ambient{position:fixed;inset:0;z-index:0;pointer-events:none;overflow:hidden}
        .pf-ambient::before{content:'';position:absolute;inset:0;background:repeating-linear-gradient(0deg,var(--line) 0 1px,transparent 1px 36px),repeating-linear-gradient(90deg,var(--line) 0 1px,transparent 1px 36px);opacity:.35}
        .pf-ambient .blob{position:absolute;border-radius:50%;filter:blur(90px);opacity:.3;animation:pfFloat 10s ease-in-out infinite}
        .pf-ambient .b1{width:420px;height:420px;background:#e33d92;top:-140px;left:8%}
        .pf-ambient .b2{width:380px;height:380px;background:#3b82f6;bottom:-150px;right:-110px;animation-delay:2.5s;opacity:.26}
        .pf-ambient .b3{width:300px;height:300px;background:#8b5cf6;top:45%;left:52%;animation-delay:5s;opacity:.2}
        @keyframes pfFloat{0%,100%{transform:translate(0,0)}50%{transform:translate(24px,-32px)}}

        body > .container{position:relative;z-index:1}
        .card{
            background:radial-gradient(circle at 50% 0%,rgba(160,107,255,.12),transparent 58%),var(--card)!important;
            border:1px solid rgba(160,107,255,.3)!important;border-radius:24px!important;
            box-shadow:0 24px 60px rgba(4,2,16,.45)!important;backdrop-filter:blur(16px);
        }
        .header h2{background:var(--gradient)!important;-webkit-background-clip:text!important;background-clip:text!important;color:transparent!important;font-weight:800!important;letter-spacing:-.03em}
        .header{border-bottom-color:var(--line)!important}
        .close-btn-card{display:grid!important;place-items:center!important;padding:0!important;line-height:1!important}
        .close-btn-card::before{display:block!important;margin:auto!important;line-height:1!important;text-align:center!important;font-size:24px!important}
        .form-control,.form-group input,.form-group select{background:rgba(255,255,255,.05)!important;border:1px solid var(--line-strong)!important;border-radius:11px!important;color:var(--text)!important}
        [data-theme="light"] .form-control,[data-theme="light"] .form-group input{background:rgba(255,255,255,.9)!important}
        input::placeholder{color:var(--muted)!important}
        input:focus{border-color:var(--violet)!important;box-shadow:0 0 0 3px rgba(160,107,255,.14)!important}
        .btn-save{background:var(--gradient)!important;color:#160a24!important;border:0!important;border-radius:11px!important;font-weight:800!important;box-shadow:0 12px 30px var(--glow)}
        .btn-save:hover{filter:brightness(1.08);transform:translateY(-2px)}
        .alert-success,.alert-error{border-radius:11px!important}

        .profile-photo-section{display:flex;align-items:center;gap:18px;margin-bottom:22px;padding:18px;border:1px solid var(--line);border-radius:16px;background:rgba(255,255,255,.03)}
        .profile-photo-preview{width:84px;height:84px;flex-shrink:0;border-radius:50%;overflow:hidden;display:grid;place-items:center;background:var(--gradient)!important;color:#160a24!important;font-size:2rem;font-weight:800;border:2px solid rgba(160,107,255,.45);box-shadow:0 10px 28px var(--glow)}
        .profile-photo-preview img{width:100%;height:100%;object-fit:cover}
        .profile-photo-actions{display:flex;flex-direction:column;gap:8px}
        .photo-btn{display:inline-flex;align-items:center;justify-content:center;min-height:36px;padding:7px 13px;border:1px solid var(--line-strong);border-radius:10px;background:rgba(255,255,255,.04);color:var(--text)!important;font-size:.76rem;font-weight:700;cursor:pointer}
        .photo-btn:hover{border-color:var(--violet);background:rgba(160,107,255,.12)}
        .photo-take{border-color:rgba(255,110,180,.4)}
        .hint{color:var(--muted)!important;font-size:.74rem;line-height:1.6}
        @media (prefers-reduced-motion:reduce){.pf-ambient .blob{animation:none}}
    </style>
    <script src="../assets/display-settings-head.js"></script>
</head>


<body>

<div class="pf-ambient" aria-hidden="true"><span class="blob b1"></span><span class="blob b2"></span><span class="blob b3"></span></div>

<div class="container">

    <div class="card">

        <!-- =================================================
             HEADER
        ================================================== -->

        <div class="header">

            <h2>
                ⚙️ Edit Profile
            </h2>

            <a
                href="help_board.php"
                class="close-btn-card"
                title="Back"
            >

                <svg
                    viewBox="0 0 24 24"
                >

                    <line
                        x1="18"
                        y1="6"
                        x2="6"
                        y2="18"
                    ></line>

                    <line
                        x1="6"
                        y1="6"
                        x2="18"
                        y2="18"
                    ></line>

                </svg>

            </a>

        </div>


        <!-- =================================================
             SUCCESS MESSAGE
        ================================================== -->

        <?php if (isset($_SESSION['success_msg'])): ?>

            <div class="alert-success">

                <?php

                echo h(
                    $_SESSION['success_msg']
                );

                unset(
                    $_SESSION['success_msg']
                );

                ?>

            </div>

        <?php endif; ?>


        <!-- =================================================
             ERROR MESSAGE
        ================================================== -->

        <?php if (!empty($error_msg)): ?>

            <div class="alert-error">

                <?php
                echo h($error_msg);
                ?>

            </div>

        <?php endif; ?>


        <!-- =================================================
             PROFILE FORM
        ================================================== -->

        <form
            action="student_profile.php"
            method="POST"
            enctype="multipart/form-data"
        >

            <!-- =============================================
                 PROFILE PHOTO
            ============================================== -->

            <div class="profile-photo-section">

                <div class="profile-photo-preview" id="profilePreview">

                    <?php if ($profile_pic !== ''): ?>

                        <img src="<?php echo h($profile_pic); ?>" alt="Your profile photo">

                    <?php else: ?>

                        <span><?php echo h(strtoupper(mb_substr((string)$user['full_name'], 0, 1))); ?></span>

                    <?php endif; ?>

                </div>

                <div class="profile-photo-actions">

                    <label class="photo-btn" for="profile_pic_input">Choose Photo</label>

                    <label class="photo-btn photo-take">Take Photo
                        <input type="file" id="profile_camera" name="profile_pic_camera" accept="image/*" capture="environment" hidden>
                    </label>

                    <input
                        type="file"
                        id="profile_pic_input"
                        name="profile_pic"
                        accept="image/jpeg,image/png,image/webp"
                        hidden
                    >

                    <p class="hint">JPG, PNG or WEBP. Max 5 MB. Your photo will appear on your Help Board posts.</p>

                </div>

            </div>

            <!-- =============================================
                 FULL NAME
            ============================================== -->

            <div class="form-group">

                <label>
                    Full Name
                </label>

                <input
                    type="text"
                    name="full_name"
                    class="form-control"
                    value="<?php
                        echo h(
                            $user['full_name']
                        );
                    ?>"
                    required
                >

            </div>


            <!-- =============================================
                 EMAIL
            ============================================== -->

            <div class="form-group">

                <label>
                    Email Address
                </label>

                <input
                    type="email"
                    name="email"
                    class="form-control"
                    value="<?php
                        echo h(
                            $user['email']
                        );
                    ?>"
                    required
                >

            </div>


            <!-- =============================================
                 SAVE
            ============================================== -->

            <button
                type="submit"
                class="btn-save"
            >
                Save Changes
            </button>

        </form>

    </div>

</div>
<script src="../assets/cloudinary_upload.js"></script>
    <script src="../assets/dashboard-theme-body.js" defer></script>
    <script>
    (function () {
        'use strict';

        const mainInput = document.getElementById('profile_pic_input');
        const cameraInput = document.getElementById('profile_camera');
        const preview = document.getElementById('profilePreview');

        if (!mainInput || !cameraInput || !preview) return;

        function showImage(file) {
            if (!file) return;
            preview.innerHTML = '';
            const img = document.createElement('img');
            img.alt = 'Your profile photo';
            img.src = URL.createObjectURL(file);
            preview.appendChild(img);
        }

        mainInput.addEventListener('change', function () {
            showImage(mainInput.files[0]);
        });

        cameraInput.addEventListener('change', function () {
            showImage(cameraInput.files[0]);
        });
    })();
    </script>

<?php include __DIR__ . '/student_guide.php'; ?>
</body>
</html>
