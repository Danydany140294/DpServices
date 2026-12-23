<?php

// Session 3, point 36 : style de code commun (règles Symfony, sans règle « risquée »).
// Vérifié en CI par « vendor/bin/php-cs-fixer check --diff ».
$finder = (new PhpCsFixer\Finder())
    ->in(__DIR__)
    ->exclude(['var', 'node_modules', 'public/build'])
    ->notPath([
        'config/bundles.php',
        'config/reference.php',
    ])
;

return (new PhpCsFixer\Config())
    ->setRiskyAllowed(false)
    ->setRules([
        '@Symfony' => true,
    ])
    ->setFinder($finder)
;
