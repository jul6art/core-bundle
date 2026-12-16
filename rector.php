<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\ClassMethod\RemoveEmptyClassMethodRector;
use Rector\Php80\Rector\Class_\ClassPropertyAssignToConstructorPromotionRector;
use Rector\Symfony\Symfony80\Rector\Class_\RemoveEraseCredentialsRector;

return RectorConfig::configure()
    ->withPaths([
        __DIR__.'/CoreBundle.php',
        __DIR__.'/DependencyInjection',
        __DIR__.'/Test',
        __DIR__.'/Entity',
        __DIR__.'/EntityListener',
        __DIR__.'/Event',
        __DIR__.'/EventListener',
        __DIR__.'/Factory',
        __DIR__.'/Manager',
        __DIR__.'/Repository',
        __DIR__.'/Service',
        __DIR__.'/Tests',
    ])
    // No argument: the target PHP version is read from the "php" constraint in
    // composer.json, so the rule set follows the bundle instead of drifting.
    ->withPhpSets()
    ->withPreparedSets(
        deadCode: true,
        codeQuality: true,
        typeDeclarations: true,
        privatization: true,
        // codingStyle: since Rector 2.9, earlyReturn is deprecated and its rules live in codeQuality and codingStyle.
        codingStyle: true,
        doctrineCodeQuality: true,
        symfonyCodeQuality: true,
    )
    ->withAttributesSets(symfony: true, doctrine: true, phpunit: true)
    ->withComposerBased(doctrine: true, symfony: true, phpunit: true)
    ->withSkip([
        // Doctrine entities keep their mapped properties out of the constructor, so
        // the test fixtures stay representative of real consumer code.
        ClassPropertyAssignToConstructorPromotionRector::class => [
            __DIR__.'/Tests/Fixtures/Entity',
        ],
        // ⚠️ `eraseCredentials()` left `UserInterface` in Symfony 8, and Rector reasons on the version
        // installed locally: it removes the method from the test users. It is still declared by the
        // interface on 7.4, where the classes would turn abstract and fail to load — the `lowest deps`
        // job. A bundle promising `^7.4 || ^8.0` keeps both. Same skip as admin-bundle.
        RemoveEraseCredentialsRector::class,
        // The same reason, seen from deadCode: with Symfony 8 installed, the empty `eraseCredentials()` of the test users
        // implements no interface any more and Rector 2.9 deletes it — on 7.4 the anonymous classes would not load.
        RemoveEmptyClassMethodRector::class => [
            __DIR__.'/Tests/Translation/Locale/LocalePreferenceTest.php',
            __DIR__.'/Tests/Translation/Locale/SourcesTest.php',
        ],
    ])
    ->withImportNames(importShortClasses: false, removeUnusedImports: true);
