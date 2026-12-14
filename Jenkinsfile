@Library(['dockerHelpers', 'testing', 'deploy', 'pipelines']) _

// eSoul's shared `laravelPipeline` step (library `pipelines`): checkout, static checks (composer validate,
// PHPStan, Pint, dependency audit), PHP tests, a test build of the image on pull requests and, from the
// branches below, the multi-architecture image release. Stages, timeouts and credentials are described in
// `pipelines/vars/laravelPipeline.txt` of the eSoul-cz/jenkins-libraries repository.
// `esoul-guidelines check` runs by itself (stage `Guidelines check`, from the project's own `vendor/`) because the project has an
// `esoul-guidelines.lock`: nothing to configure here, and no `extraChecks` entry for it.
//
// Adopting the template: set `image` to the release image name of the application (lowercase letters,
// digits, `_`, `.`, `-`; it is pushed to the `registry` namespace) and, to deploy after the release, add
// `stack: '<komodo stack>'` to the deploy rule and set `komodoCredentialsId` to the job's own Komodo key. Without
// `stack` nothing is deployed and the key is not used.
laravelPipeline(
    image: 'replace-with-app-name',
    nodeImage: 'node:26',

    // The step's default audit fails only on critical advisories. This replaces the default list with the
    // unfiltered audit that general/dependencies.md asks for; an advisory that cannot be fixed yet goes into
    // `auditConfig.ignoreGhsas` of pnpm-workspace.yaml, with a reason and a review date.
    nodeStaticChecks: [
        [name: 'Dependency audit', command: 'pnpm audit'],
    ],

    // This variant has no JavaScript linting or unit tests, only the asset build. The step runs
    // it with the Wayfinder routes pre-generated; the production image runs the same build.
    node: [
        eslint: false,
        prettier: false,
        typecheck: false,
        test: false,
        additionalTests: [
            [name: 'Build', command: 'pnpm run build', env: [PHP_ARTIFACTS_PREGENERATED: 'true']],
        ],
    ],

    // Release images are built and pushed from these branches.
    deploy: [[branches: ['main', 'master']]],
    // The job's own Komodo key, which a rule with `stack` deploys with: a Username with password credential
    // `komodo-deploy-<repository>` in the job's folder (the API key and secret of a non-admin Komodo service user
    // `jenkins-<repository>` that may only Execute this job's stacks).
    komodoCredentialsId: 'komodo-deploy-replace-with-repository',

    // Addons add options of the pipeline here (a slot of the template; keep this line).
    // @esoul-addon i18n
    extraPrepareCommands: ['php artisan translations:compile', 'php artisan texts:cache:compile'],
    // @esoul-addon-end i18n
    // @esoul-slot pipeline-options
)
