<?php
// The judge area's "Resultados" link. Not index.php itself because nginx gives
// this one the forum session always, with or without the staff cookie: a judge
// who lost the cookie gets it here (src/bootstrap.php).
require __DIR__ . '/index.php';
