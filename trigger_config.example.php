<?php
// Copy this file to trigger_config.php on orangecore.net (same folder as trigger_action.php)
// and paste your GitHub token below. Do NOT put the real token on GitHub.
// Because it is a .php file, visitors who open it see a blank page, not the token.
//
// Token: https://github.com/settings/personal-access-tokens/new
//   Resource owner: ngsmetadvisor   Repository access: only station-hourly
//   Repository permissions: Actions = Read and write  (Contents = Read-only is added automatically)
return [
    'token' => 'PASTE_YOUR_GITHUB_TOKEN_HERE',
    'repo'  => 'ngsmetadvisor/station-hourly',
];
