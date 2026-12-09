# Patient personal account

Dear {name},

Your study results and documents are available on the portal at any time.

[[box Sign in with a link]]
[[if link]]
Point your phone camera at the QR code or open the link in a browser: no password needed.
[[qr {link}]]
[[/if]]
[[if !link]]
No link has been issued.
[[/if]]
[[/box]]

[[if password | !link]]
[[box Sign in with a password]]
[[field Portal address | {portal}]]
[[field Login (phone number) | {login}]]
[[if password]]
[[secret Password | {password}]]
This is a temporary password: change it on the portal after your first sign-in.
[[/if]]
[[if !password]]
[[field Password | —]]
[[/if]]
[[/box]]
[[/if]]

[[warn]]
Keep this booklet in a safe place and do not share it: the link and password open your medical data.
[[/warn]]
