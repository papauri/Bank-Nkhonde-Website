// Bank Nkhonde onboarding browser pass: node tests/browser/onboarding.mjs
// Folded into tests/browser/full_pass.mjs. Reason: with mail configured, email confirmation now gates group creation,
// so the old wizard-only run (no mail sink, no confirm step) can no longer finish. full_pass.mjs runs the same wizard,
// preset-rules (rules.get) and platform-403 checks under the mail sink (tests/browser/mail_sink.php, no real mail),
// plus the confirm-email, invite, reset, logo/avatar, banner and 375px flows. This file just runs it.
await import('./full_pass.mjs');
