# Exact Flarum 1.8.17 compatibility audit

## Scope and verdict

This is a **source-contract audit**, not a claim that a complete installed forum or browser scenario passed. The independent copy targets Composer package `mc-xiaonan/xnchat1817`, author `MC-xiaonan`, repository `https://github.com/MC-xiaonan/XNChat1817`, and **exactly** `flarum/core: 1.8.17`. PHP remains `^8.1` (PHP 8.1+, below PHP 9), even though core itself can support older PHP. The package identity and constraints were read from [the extension manifest](../composer.json#L2-L9).

The examined backend and frontend extension points exist in the exact 1.8.17 source. No 1.8.17-specific PHP API shim or replacement UserCard extension point is justified by the comparison. There is one material frontend behavioral difference: core 1.8.17 does not have 1.8.22's offline GET deferral/retry and connectivity alerts. Compatibility is **not** security equivalence to 1.8.22.

Only this new report is owned by this audit. No PHP, JavaScript, original-version source, core reference, remote system, or validation harness was modified by the auditor. The parent task owns fixes, executable validation, packaging, and inherited-document correction.

## Exact evidence and method

The supplied trees, not a guessed release branch, were compared:

- New core: [1.8.17 manifest](../reference/core-1.8.17/flarum-core-bbf6d4c114778d231ed8b2c391fa5179a68a19f2/composer.json), source commit `bbf6d4c114778d231ed8b2c391fa5179a68a19f2`.
- Old core: [1.8.22 manifest](../../FlarumXNChat-1.8.22/reference/core-1.8.22/flarum-core-1fd8e3636ed9fd8a9750faca2f20e4b7180ced9e/composer.json), source commit `1fd8e3636ed9fd8a9750faca2f20e4b7180ced9e`.

Executed local checks: SHA-256 comparisons of the used core contracts; recursive file inventory/hash comparison of both core PHP source and frontend source directories; unified textual diffs of every changed source file. Each tree has 556 backend source files and 240 frontend source files, with no source files unique to either tree. Exactly 13 backend files and one frontend file differ. Core Composer manifests are byte-identical. This does not establish identical installed dependency versions: a real runtime must resolve and verify its own exact core package and lock data.

A Git diff attempt could not run because Git was absent from PATH. Python's standard-library unified diff was then used successfully. No application tests were executed by this auditor, and no inherited test count is evidence for this copy.

## Backend contracts actually used

| Area | Exact 1.8.17 contract and source finding | Assessment |
| --- | --- | --- |
| API routes | [Routes](../reference/core-1.8.17/flarum-core-bbf6d4c114778d231ed8b2c391fa5179a68a19f2/src/Extend/Routes.php) provides fluent GET/POST/PATCH/DELETE registration and resolves handlers via the route factory. [RouteHandlerFactory](../reference/core-1.8.17/flarum-core-bbf6d4c114778d231ed8b2c391fa5179a68a19f2/src/Http/RouteHandlerFactory.php#L34-L42) calls `handle($request)` on a PSR request handler. Both files are byte-identical to 1.8.22. | Matches [extension routes](../extend.php#L18-L49) and the four handler classes; no abstract JSON:API controller is required. Route parameters are merged into query parameters, not guaranteed request attributes. Current handlers parse the URI path themselves. |
| Forum assets/routes | [Frontend extender](../reference/core-1.8.17/flarum-core-bbf6d4c114778d231ed8b2c391fa5179a68a19f2/src/Extend/Frontend.php) is byte-identical. | The forum assets and two SPA routes in [extension registration](../extend.php#L12-L17) use existing APIs. |
| Console and scheduling | [Console extender](../reference/core-1.8.17/flarum-core-bbf6d4c114778d231ed8b2c391fa5179a68a19f2/src/Extend/Console.php#L21-L70) supports `command(class)` and `schedule(class, callback, args)`, whose callback receives Illuminate's scheduling Event. [AbstractCommand](../reference/core-1.8.17/flarum-core-bbf6d4c114778d231ed8b2c391fa5179a68a19f2/src/Console/AbstractCommand.php#L32-L43) sets output then invokes `fire()`. Both files are byte-identical. | [CleanupCommand](../src/Console/CleanupCommand.php) and [schedule registration](../extend.php#L50-L51) match the contract. Actual dependency scheduling and overlap mutex still require runtime validation. |
| Actor extraction | [RequestUtil](../reference/core-1.8.17/flarum-core-bbf6d4c114778d231ed8b2c391fa5179a68a19f2/src/Http/RequestUtil.php#L17-L36) gets the actor from `actorReference`; `withActor` installs that reference. Byte-identical. | Harness requests must use `RequestUtil::withActor`, not only the deprecated `actor` attribute. Normal middleware supplies the reference. |
| Permissions | [User](../reference/core-1.8.17/flarum-core-bbf6d4c114778d231ed8b2c391fa5179a68a19f2/src/User/User.php#L600-L654), Guest, Gate, UserPolicy, visibility scope, and PermissionDeniedException are byte-identical. `assertCan` delegates to `can` and throws PermissionDeniedException on denial. | Existing guest-401 and permission-403 branches are supported. A real actor/gate/group setup is required to prove `xnChat.use`; a fake actor returning true does not validate this integration. |
| User fields/queries | [User accessors](../reference/core-1.8.17/flarum-core-bbf6d4c114778d231ed8b2c391fa5179a68a19f2/src/User/User.php#L313-L336) expose `display_name` via the configured display-name driver and `avatar_url` via the avatar disk when relative. ScopeVisibilityTrait is byte-identical. | [Chat serialization/search](../src/Api/ChatHandler.php#L132-L144) and [friend visibility/serialization](../src/Api/FriendHandler.php#L113-L128) use available APIs. Runtime must initialize the real display-name driver and avatar filesystem binding. |
| API base URL | [UrlGenerator](../reference/core-1.8.17/flarum-core-bbf6d4c114778d231ed8b2c391fa5179a68a19f2/src/Http/UrlGenerator.php#L52-L61) returns a collection generator; its [base method](../reference/core-1.8.17/flarum-core-bbf6d4c114778d231ed8b2c391fa5179a68a19f2/src/Http/RouteCollectionUrlGenerator.php#L63-L71) returns the configured prefixed base URL. Both byte-identical. | [Friend-code payload](../src/Api/FriendHandler.php#L44-L48) uses a valid API. Verify canonical URL and subdirectory deployment in a real configured runtime. |

## Frontend contracts and the actual behavioral delta

- [UserCard](../reference/core-1.8.17/flarum-core-bbf6d4c114778d231ed8b2c391fa5179a68a19f2/js/src/forum/components/UserCard.js#L67-L101) renders `infoItems().toArray()` and `infoItems()` returns an ItemList. It is byte-identical to 1.8.22. The [profile QR extension](../js/src/forum/index.js#L19-L30) uses the correct existing hook. A fallback to a nonexistent alternate hook is not needed for core 1.8.17.
- [Session](../reference/core-1.8.17/flarum-core-bbf6d4c114778d231ed8b2c391fa5179a68a19f2/js/src/common/Session.ts#L18-L32) has `user: User | null` and `csrfToken`; [frontend User](../reference/core-1.8.17/flarum-core-bbf6d4c114778d231ed8b2c391fa5179a68a19f2/js/src/common/models/User.tsx#L11-L35) has `displayName()` and `avatarUrl()`. Both files are byte-identical.
- [Application boot](../reference/core-1.8.17/flarum-core-bbf6d4c114778d231ed8b2c391fa5179a68a19f2/js/src/common/Application.tsx#L276-L305) runs initializers **before** pushing resources and constructing forum/session. This ordering is unchanged between releases. Register hooks during initialization; defer actor-dependent networking and mounting. The [extension initializer](../js/src/forum/index.js#L40-L51) and lazy [runtime](../js/src/forum/runtime.js#L23-L55) follow that structure at inspection time.
- [Forum compat exports](../reference/core-1.8.17/flarum-core-bbf6d4c114778d231ed8b2c391fa5179a68a19f2/js/src/forum/compat.ts#L101-L133) include LogInModal, IndexPage, HeaderSecondary and UserCard. Common, forum and admin compat source files are byte-identical to 1.8.22; imports need no renamed compatibility module.
- [Request option transformation](../reference/core-1.8.17/flarum-core-bbf6d4c114778d231ed8b2c391fa5179a68a19f2/js/src/common/Application.tsx#L437-L522) injects CSRF, overrides non-GET/POST HTTP methods using a POST/header pair, parses JSON and throws RequestError for non-2xx responses. These mechanisms are preserved in 1.8.22.
- **True difference:** 1.8.22 adds a `deferredRequests` map, offline GET deferral/deduplication/retry after `online`, and network/offline alerts. Core 1.8.17's `request()` goes directly from Mithril request failure to its error handler. The [XN request wrapper](../js/src/forum/runtime.js#L42-L51) calls this core method. Do not write a 1.8.17 test that expects 1.8.22's pending offline GET promise or automatic replay. Test failure display, polling recovery and no unintended write replay instead. No app-specific connectivity patch was made by this audit.

## Complete source differences, 1.8.17 to 1.8.22

The following are the complete changed backend files from the source inventory; paths link to the 1.8.17 side. Descriptions concern changes present in the supplied 1.8.22 tree, not a claim about release history outside these trees.

| Changed core file | Concrete addition/change in 1.8.22 | Relation to XN Chat |
| --- | --- | --- |
| [Foundation Application](../reference/core-1.8.17/flarum-core-bbf6d4c114778d231ed8b2c391fa5179a68a19f2/src/Foundation/Application.php) | VERSION changes from 1.8.17 to 1.8.22. | Verify loaded runtime version. |
| [Translator](../reference/core-1.8.17/flarum-core-bbf6d4c114778d231ed8b2c391fa5179a68a19f2/src/Locale/Translator.php) | Resolves reference values once per catalogue object, including fallback copies, via SplObjectStorage. | Translation fallback/reference behavior can differ; not a changed extension API. |
| [AbstractSearcher](../reference/core-1.8.17/flarum-core-bbf6d4c114778d231ed8b2c391fa5179a68a19f2/src/Search/AbstractSearcher.php) | Missing `q` defaults to an empty string. | XN custom user search does not invoke this searcher. |
| [EmailToken](../reference/core-1.8.17/flarum-core-bbf6d4c114778d231ed8b2c391fa5179a68a19f2/src/User/EmailToken.php), [PasswordToken](../reference/core-1.8.17/flarum-core-bbf6d4c114778d231ed8b2c391fa5179a68a19f2/src/User/PasswordToken.php), [RegistrationToken](../reference/core-1.8.17/flarum-core-bbf6d4c114778d231ed8b2c391fa5179a68a19f2/src/User/RegistrationToken.php) | Explicit string primary-key types prevent integer coercion during token lookups. | Host authentication security, not XN's own friend token implementation. |
| [AbstractSerializeController](../reference/core-1.8.17/flarum-core-bbf6d4c114778d231ed8b2c391fa5179a68a19f2/src/Api/Controller/AbstractSerializeController.php) | Removes invisible first/last/most-relevant discussion posts from eager-loaded relations. | XN handlers implement PSR handlers directly. |
| [BasicDiscussionSerializer](../reference/core-1.8.17/flarum-core-bbf6d4c114778d231ed8b2c391fa5179a68a19f2/src/Api/Serializer/BasicDiscussionSerializer.php) | Visibility-checks lazy-loaded discussion-post relations. | No XN discussion serialization dependency. |
| [Discussion content](../reference/core-1.8.17/flarum-core-bbf6d4c114778d231ed8b2c391fa5179a68a19f2/src/Forum/Content/Discussion.php) | Fetches primary `/posts` data for the displayed page instead of collecting post-shaped included resources. | Does not alter the chat SPA routes. |
| [AssetsPublishCommand](../reference/core-1.8.17/flarum-core-bbf6d4c114778d231ed8b2c391fa5179a68a19f2/src/Foundation/Console/AssetsPublishCommand.php) | Writes published bundles with explicit JavaScript MIME type. | Actual browser asset delivery must be checked, not inferred from a successful build. |
| [InfoCommand](../reference/core-1.8.17/flarum-core-bbf6d4c114778d231ed8b2c391fa5179a68a19f2/src/Foundation/Console/InfoCommand.php) | Guards calls to `exec` when disabled. | Core diagnostic limitation, not cleanup-command API. |
| [EditUserHandler](../reference/core-1.8.17/flarum-core-bbf6d4c114778d231ed8b2c391fa5179a68a19f2/src/User/Command/EditUserHandler.php) | Validates positive integer group IDs and uses administrator ID constant. | Security affects the host permission boundary, not the XN permission method signature. |
| [RegisterUserHandler](../reference/core-1.8.17/flarum-core-bbf6d4c114778d231ed8b2c391fa5179a68a19f2/src/User/Command/RegisterUserHandler.php) | Replaces active_url validation with host parsing and rejects numeric alternate, localhost and reserved-address avatar targets. | Host registration/avatar-fetch hardening; XN does not backport it. |

The sole changed frontend file is [common Application](../reference/core-1.8.17/flarum-core-bbf6d4c114778d231ed8b2c391fa5179a68a19f2/js/src/common/Application.tsx), with the connectivity changes described above.

**Security boundary:** pinning to 1.8.17 intentionally leaves out hardening visible in the supplied 1.8.22 source. This audit does not certify those older core paths as safe, repair them, or recommend downgrading a production forum. Extension compatibility cannot compensate for host authentication, privilege-escalation, avatar-fetch or discussion-visibility flaws.

## Validation status and required parent checks

**Verified here:** exact file inventories, byte identity of the listed unchanged contracts, textual source differences, and reading the extension call sites against exact 1.8.17 implementations. This is static evidence only.

**Not executed here / still requiring fresh evidence:**

1. Boot a real local Flarum runtime whose loaded core is the supplied exact 1.8.17 reference; enable the independently named extension, apply migrations, resolve all handlers through the real container, and invoke cleanup plus schedule registration.
2. Exercise guest, denied actor, allowed actor, target-user visibility, custom display name, null/relative/absolute avatar, and configured API base URL. Build PSR test requests with the actorReference contract and initialize real Flarum services instead of substituting convenient fake field behavior.
3. Exercise real middleware CSRF and method override for PATCH/DELETE, JSON body parsing, and routes under a forum subdirectory. Direct handler tests do not prove middleware compatibility.
4. Build and load forum/admin bundles against core 1.8.17, verify compat import resolution, ordinary forum boot with no eager runtime work, UserCard QR insertion/login prompt, chat/friends direct routes and session-change teardown.
5. Test network failure/offline recovery without 1.8.22's deferred GET semantics; verify errors remain visible and writes are not silently retried by core.
6. Run fresh frontend/backend regressions and record exact commands, runtime versions, counts and limitations in the parent-owned validation documentation. Do not reuse an inherited “79 passed” statement as evidence for this copy. A harness pointed at 1.8.22, or a stub-only test, cannot establish exact 1.8.17 runtime compatibility.

No runtime outcome or test total is claimed by this report. Parent verification may subsequently narrow the uncertainty list with independently recorded evidence.
