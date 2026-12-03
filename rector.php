<?php declare(strict_types=1);

use Frosh\Rector\Rule\v68\EntitySearchResultGetEntitiesRector;
use Rector\Caching\ValueObject\Storage\FileCacheStorage;
use Rector\CodeQuality\Rector\BooleanAnd\SimplifyEmptyArrayCheckRector;
use Rector\CodeQuality\Rector\Empty_\SimplifyEmptyCheckOnEmptyArrayRector;
use Rector\CodeQuality\Rector\Identical\StrlenZeroToIdenticalEmptyStringRector;
use Rector\CodeQuality\Rector\Ternary\TernaryEmptyArrayArrayDimFetchToCoalesceRector;
use Rector\CodingStyle\Rector\FuncCall\CountArrayToEmptyArrayComparisonRector;
use Rector\Config\RectorConfig;
use Rector\Php55\Rector\Class_\ClassConstantToSelfClassRector;
use Rector\Php55\Rector\String_\StringClassNameToClassConstantRector;
use Rector\Php70\Rector\Ternary\TernaryToNullCoalescingRector;
use Rector\Php74\Rector\Property\RestoreDefaultNullToNullableTypePropertyRector;
use Rector\Php80\Rector\Class_\ClassPropertyAssignToConstructorPromotionRector;
use Rector\Strict\Rector\Empty_\DisallowedEmptyRuleFixerRector;

return RectorConfig::configure()
    ->withSymfonyContainerXml(__DIR__ . '/var/cache/static_phpstan_dev/Shopware_Core_DevOps_StaticAnalyze_StaticAnalyzeKernelPhpstan_devDebugContainer.xml')
    // resolves container->get('<service id>') to the service class during rule analysis, the same
    // way phpstan-symfony does for the phpstan runs; type-based rules cannot see through the
    // container lookup without it
    ->withPHPStanConfigs([__DIR__ . '/rector-phpstan.neon'])
    ->withPaths([
        __DIR__ . '/src',
        __DIR__ . '/tests',
    ])
    ->withFileExtensions(['php'])
    // bigger chunks keep the workers busy with actual analysis instead of per-chunk overhead
    ->withParallel(jobSize: 128)
    ->withPhpSets(php80: true)
    ->withSkip([
        __DIR__ . '/src/Core/Framework/Script/ServiceStubs.php',

        '**/vendor/*',
        '**/node_modules/*',
        '**/Resources/*',

        // turns class alias strings kept for backwards compatibility into class constants
        StringClassNameToClassConstantRector::class,
        // renames constructor parameters to the property name
        ClassPropertyAssignToConstructorPromotionRector::class,
        // changes uninitialized properties to null
        RestoreDefaultNullToNullableTypePropertyRector::class,
        TernaryToNullCoalescingRector::class,

        // BC test deliberately covering the deprecated delegations until their removal
        EntitySearchResultGetEntitiesRector::class => [
            __DIR__ . '/tests/unit/Core/Framework/DataAbstractionLayer/Search/EntitySearchResultTest.php',
        ],
    ])
    ->withCache(
        cacheDirectory: __DIR__ . '/var/cache/rector',
        cacheClass: FileCacheStorage::class,
    )
    ->withRules([
        // Guards against the deprecated collection surface of EntitySearchResult (see #18655)
        EntitySearchResultGetEntitiesRector::class,
        ClassConstantToSelfClassRector::class,
        SimplifyEmptyArrayCheckRector::class,
        SimplifyEmptyCheckOnEmptyArrayRector::class,
        StrlenZeroToIdenticalEmptyStringRector::class,
        TernaryEmptyArrayArrayDimFetchToCoalesceRector::class,
    ])
;
