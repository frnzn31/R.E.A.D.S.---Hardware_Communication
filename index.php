<?php
session_start();
include 'dbconnection.php';

// Get current system information
$result = mysqli_query($conn, "SELECT * FROM system_tbl LIMIT 1");
$system = mysqli_fetch_assoc($result);

$information_photos = [];
$gallery_photos = [];
$staff_photos = [];
$library_logo = null;

// Information & Services photos
$information_result = $conn->query("
    SELECT *
    FROM photo_settings
    WHERE category = 'information'
    ORDER BY display_order ASC, id ASC
");
while ($row = $information_result->fetch_assoc()) {
    $information_photos[] = $row;
}

// Gallery Information
$gallery_result = $conn->query("
    SELECT *
    FROM photo_settings
    WHERE category = 'gallery'
    ORDER BY display_order ASC, id ASC
");

while ($row = $gallery_result->fetch_assoc()) {
    $gallery_photos[] = $row;
}

// Staff photos
$staff_result = $conn->query("
    SELECT *
    FROM photo_settings
    WHERE category = 'staff'
    ORDER BY display_order ASC, id ASC
");

while ($row = $staff_result->fetch_assoc()) {
    $staff_photos[] = $row;
}

// Library Logo
$logo_result = $conn->query("
    SELECT *
    FROM photo_settings
    WHERE category = 'library_logo'
    LIMIT 1
");

$library_logo = $logo_result->fetch_assoc();

?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cavite State University - General Trias City Campus Library</title>

    <!--BOOTSTRAP-->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

    <!-- Bootstrap Icons -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

    <!--CSS & JS -->
    <link rel="stylesheet" href="assets/library.css?v=1.2">
    <script src="assets/library.js?v=1.1"></script>

</head>

<body class="d-flex flex-column min-vh-100 m-0 bg-light">

    <!-- Navigation -->
    <header class ="site-header bg-success">

        <div class="nav-container">
        
            <a href="index.php" class="header-brand" aria-label="CvSU-Gentri Library home">
                <img src="assets/image/cvsu.png" alt="" width="60">
                <span class="text-white">CvSU-Gentri Library</span>
            </a>

             <!-- BUTTON -->
            <button id="menuButton" class="menu-button" type="button" aria-label="Open navigation">
                <i class="bi bi-list"></i>
            </button>

            <nav id="mainNavigation" class="main-navigation">

                <a href="index.php" class="btn text-white nav-custom">HOME</a>
                <a href="about.php" class="btn text-white nav-custom">ABOUT</a>
                <a href="#" class="btn text-white nav-custom">KOHA</a>

        
                <div class="dropdown">
                    <button class="btn text-white" type="button" data-bs-toggle="dropdown">SERVICES</button>
                    <ul class="dropdown-menu">
                        <li><a class="dropdown-item" href="services/attendance.php">ATTENDANCE</a></li>
                        <li><a class="dropdown-item" href="services/book_catalog.php">BOOK CATALOG</a></li>
                        <li><a class="dropdown-item" href="services/borrowing.php">BORROWING</a></li>
                        <li><a class="dropdown-item" href="services/returning.php">RETURNING</a></li>
                    </ul>
                </div>

                <div class="dropdown">
                    <button class="btn text-white" type="button" data-bs-toggle="dropdown">PORTAL</button>
                    <ul class="dropdown-menu">
                        <li><a class="dropdown-item" href="librarian/index.php">LIBRARIAN</a></li>
                        <li><a class="dropdown-item" href="user/index.php">USER</a></li>
                    </ul>
                </div>
            </nav>
        </div>
    </header>

    <section class="text-success text-center py-5">
        <div class="container">
            <?php if ($library_logo): ?>
                <img src="<?= htmlspecialchars($library_logo['photo_path']) ?>"
                class="img-fluid mb-3" width="200" alt="<?= htmlspecialchars($library_logo['photo_name']) ?>">

            <?php endif; ?>

            <h3 class="library-info"><?= htmlspecialchars($system['library_name']); ?></h3>
            <h5 class="library-info"><?= htmlspecialchars($system['library_hours']); ?></h5>
        </div>
    </section>

    <section class="bg-white pt-4 pb-0">
        <div class="container p-3">
            <h3 class="fw-bold text-success">Overview</h3>
            <p class="home-sentence text-secondary p-2">
                <?= nl2br(htmlspecialchars($system['overview'] ?? '')); ?>
            </p>
        </div>
    </section>

    <section class="container pt-4 pb-0 text-success">
        <div class="p-3">
            <h3 class="fw-bold mb-4">Information & Services</h3>
        </div>
        <section class="container pt-2 pb-5">
            <div id="library_carousel" class="carousel slide" data-bs-ride="carousel" data-bs-interval="5000">
                <!-- Images -->
                <div class="carousel-inner">
                    <?php foreach ($information_photos as $index => $photo): ?>
                        <div class="carousel-item <?= $index === 0 ? 'active' : '' ?>">
                            <img src="<?= htmlspecialchars($photo['photo_path']) ?>"
                            class="d-block library-image"alt=" <?= htmlspecialchars($photo['photo_name']) ?>">
                        </div>
                    <?php endforeach; ?>
                </div>

                <!-- Indicators -->
                <div class="carousel-indicators">
                    <?php foreach ($information_photos as $index => $photo): ?> 
                        <button type="button" data-bs-target="#library_carousel"
                            data-bs-slide-to="<?= $index ?>"
                            class="<?= $index === 0 ? 'active' : '' ?>"
                            aria-label="Slide <?= $index + 1 ?>">
                        </button>
                    <?php endforeach; ?>
                </div>

                <!-- Previous Arrow -->
                <button class="carousel-control-prev" type="button" data-bs-target="#library_carousel" data-bs-slide="prev">
                    <span class="carousel-control-prev-icon"></span>
                </button>
                
                <!-- Next Arrow -->
                <button class="carousel-control-next" type="button" data-bs-target="#library_carousel" data-bs-slide="next">
                    <span class="carousel-control-next-icon"></span>
                </button> 
            </div>
        </section>
    </section>

    <section class="bg-white pt-4 pb-0 text-success">
        <div class="container p-3">
            <h3 class="fw-bold mb-4">Gallery</h3>
        </div>

        <section class="container pt-2 pb-5">
            <div id="gallery_carousel" class="carousel slide" data-bs-ride="carousel" data-bs-interval="5000">
                <!-- Images -->
                <div class="carousel-inner">
                    <?php foreach ($gallery_photos as $index => $photo): ?>
                        <div class="carousel-item <?= $index === 0 ? 'active' : '' ?>">
                            <img src="<?= htmlspecialchars($photo['photo_path']) ?>"
                            class="d-block library-image" alt="<?= htmlspecialchars($photo['photo_name']) ?>">
                        </div>
                    <?php endforeach; ?>
                </div>
                
                <!-- Indicators -->
                <div class="carousel-indicators">
                    <?php foreach ($gallery_photos as $index => $photo): ?>   
                        <button type="button" data-bs-target="#gallery_carousel" data-bs-slide-to="<?= $index ?>"
                            class="<?= $index === 0 ? 'active' : '' ?>"
                            aria-label="Slide <?= $index + 1 ?>">
                        </button>
                    <?php endforeach; ?>
                </div>
                
                <!-- Previous Arrow -->
                <button class="carousel-control-prev" type="button" data-bs-target="#gallery_carousel" data-bs-slide="prev">
                    <span class="carousel-control-prev-icon"></span>
                </button>

                <!-- Next Arrow -->
                <button class="carousel-control-next" type="button" data-bs-target="#gallery_carousel" data-bs-slide="next">
                    <span class="carousel-control-next-icon"></span>
                </button>
            </div>
        </section>
    </section>

    <section class="container pt-4 pb-0 mb-5 text-success">
        <div class="p-3">
            <h3 class="fw-bold mb-4">Campus Library Staff</h3>
            <div class="staff-images">
                <?php foreach ($staff_photos as $photo): ?>
                    <img src="<?= htmlspecialchars($photo['photo_path']) ?>"
                    alt="<?= htmlspecialchars($photo['photo_name']) ?>">
                <?php endforeach; ?>
            </div>
        </div>
    </section>

    <footer class="bg-success text-white py-5 mt-auto">
        <div class="container">
            <div class="row gy-4 align-items-start">

                 <!-- Logo -->
                <div class="col-12 col-md-6 col-lg-3 text-center">
                    <a href="index.php">
                        <img src="assets/image/cvsu.png" alt="CvSU General Trias City Campus"  class="footer-logo mb-3">
                    </a>
                    <h6 class="fw-bold mb-0">GENERAL TRIAS CITY CAMPUS</h6>
                </div>

                <!-- Sitemap -->
                <div class="col-12 col-md-6 col-lg-3">                    
                    <h4 class="fw-bold mb-4 sitemap-position">Sitemap</h4>
                    <ul class="list-unstyled footer-links">
                        <li><a href="index.php"><i class="bi bi-chevron-right"></i> Home</a></li>
                        <li><a href="about.php"><i class="bi bi-chevron-right"></i> About</a></li>
                        <li><a href="services/book_catalog.php"><i class="bi bi-chevron-right"></i>Koha</a></li>
                        <li><a href="user/index.php"><i class="bi bi-chevron-right"></i>Login</a></li>
                    </ul>
                </div>

           
                <!-- Contact -->
                <div class="col-12 col-md-6 col-lg-3">
                    <h4 class="fw-bold mb-4 contact-position">Contact Us</h4>
                    <div class="footer-contact">
                        <a href="https://maps.google.com/?q=P.+Burgos+St.+Vibora+General+Trias+Cavite" target="_blank">
                            <i class="bi bi-house-door-fill"></i>
                            <span>P. Burgos St., Vibora, General Trias, Cavite</span>
                        </a>
                    
                        <a href="mailto:cvsugeneraltriaslibrary@cvsu.edu.ph">
                            <i class="bi bi-envelope"></i>
                            <span>cvsugeneraltriaslibrary@cvsu.edu.ph</span>
                        </a>

                        <a href="https://www.facebook.com/cvsugentriaslibrary">
                            <i class="bi bi-facebook"></i>
                            <span>Cavite State University - General Trias Campus Library</span>
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </footer>
</body>
</html>
