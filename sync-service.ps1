# Refresh CRON/service from repo-root cron PHP files (run after editing root copies).
$Root = Split-Path -Parent $PSScriptRoot
$Dest = Join-Path $PSScriptRoot "service"
$files = @(
    "cron_daemon.php", "cron_tick.php", "cron_invoker.php", "cron_store.php",
    "cron_schedule.php", "cron_pending.php", "job_history_store.php",
    "env.php", "provider_config.php", "groq_model_limits.php", "gemini_model_limits.php"
)
foreach ($f in $files) {
    Copy-Item (Join-Path $Root $f) (Join-Path $Dest $f) -Force
}
Write-Host "Synced $($files.Count) files into CRON/service"
