# WhatsApp Auto-Reply

A free public website where anyone can connect their WhatsApp Business number
(via Meta's official WhatsApp Cloud API) and get automatic replies with memory
of past conversations.

Plain **PHP 8 + MySQL (PDO)** — no frameworks, no paid services, no background
processes. Everything runs on webhook hits and page loads, so it works on
InfinityFree's free hosting.

Live at: **https://whatsapp-autoreply.infinityfreeapp.com**

## How it replies (the rules)

1. **New chat** (first message ever from a number): replies **at once** with the
   new-chat greeting.
2. **Old chat**: replies with the old-chat greeting **only if** the owner has
   not sent any message in that chat within the last *reply delay* minutes
   (default 5), **and** no greeting has been sent yet in this thread.
3. **After a greeting**, follow-ups are **not** auto-answered — the chat is
   marked *Needs reply* in the dashboard so the owner can answer. A "thread"
   ends when the owner replies (from the dashboard): that resets things, so a
   later message after the delay may be greeted again.
4. **Keyword replies (FAQ)**: if the incoming text contains a keyword
   (case-insensitive), that rule's reply is sent **instead of** the greeting —
   still respecting rules 2 and 3.
5. Group chats are never auto-replied to (the Cloud API is 1:1 anyway).
6. If auto-reply is switched off, nothing is sent; chats are marked as
   needing a reply.

Smart replies are keyword-based — no paid AI service is needed. Meta gives
every WhatsApp Business number **1,000 free conversations a month**; this site
never spends money, it just replies.

## Files

| File | What it does |
|---|---|
| `config.php` | DB credentials (placeholders — fill at deploy) + `BASE_URL`. |
| `lib.php` | Shared helpers: PDO connection, sessions, CSRF tokens, auth, page chrome (header/footer + CSS). |
| `reply.php` | The reply-decision logic (`decide_reply()` etc.) + Graph API helpers. Shared by `webhook.php` and the tests. |
| `install.php` | One-time installer: creates all 6 tables. **Delete it after running.** |
| `index.php` | Public landing page (what it does, free-tier note, 3 steps, the "number leaves the phone app" warning). |
| `signup.php` / `login.php` / `logout.php` | Email + password auth (`password_hash`, sessions, CSRF on all forms). |
| `connect.php` | Save Phone Number ID + permanent access token + verify token (random, generated); "Test connection" button calls the Graph API; shows the exact webhook URL + verify token to paste into Meta. |
| `webhook.php` | Meta webhook: GET verification (`hub.mode`/`hub.verify_token`/`hub.challenge`), POST message handling, optional `X-Hub-Signature-256` check when an app secret is stored. |
| `dashboard.php` | Connection status, auto-reply on/off toggle, greetings + delay settings, keyword-reply manager, conversation list with full history + "Needs reply" badges, monthly stats, and a reply box. |
| `tests/test_reply_logic.php` | Logic tests (SQLite in-memory): `php tests/test_reply_logic.php`. |
| `.htaccess` | Blocks direct web access to `config.php`, `lib.php`, `reply.php` and `webhook.log`. |

## Database tables

- `users` — id, email (unique), password_hash, created_at
- `whatsapp_accounts` — id, user_id (unique — one account per user in v1),
  phone_number_id, access_token, verify_token, app_secret (optional),
  business_name, is_active, created_at
- `conversations` — id, account_id, contact_phone, contact_name,
  last_message_at, greeted_once, needs_reply, created_at
- `messages` — id, conversation_id, direction (`in`/`out`), body, created_at
- `settings` — id, account_id (unique), new_chat_greeting, old_chat_greeting,
  reply_delay_minutes (default 5), auto_reply_on (default 1)
- `faq_rules` — id, account_id, keyword, reply, created_at

## Deploy on InfinityFree

1. In the InfinityFree client area, create a subdomain
   `whatsapp-autoreply.infinityfreeapp.com` (or use your own domain) and a
   MySQL database (note the host, database name, username and password —
   the host is usually something like `sqlXXX.infinityfree.com`, **not**
   `localhost`).
2. Upload all files to the subdomain's `htdocs` folder.
3. Edit `config.php`: fill in `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS`
   and check `BASE_URL`.
4. Open `https://whatsapp-autoreply.infinityfreeapp.com/install.php` and
   click **Create tables**. You should see "Installation complete".
5. **Delete `install.php` from the server now.**
6. Sign up an account on the site, then connect your number (below).

## Connect a WhatsApp number (Meta setup, per user)

1. Create a free account at https://developers.facebook.com (Meta for
   Developers) and create an **app** (type: Business).
2. In the app dashboard, add the **WhatsApp** product.
3. Under WhatsApp → API Setup you will see a **test phone number** — use this
   first. (It can send/receive with a few test recipients.)
4. Copy the **Phone Number ID** and create a **permanent access token**:
   the temporary token shown on that page expires in hours — for a lasting
   connection, create a system user (Business Settings → Users → System Users,
   give it `whatsapp_business_messaging` permission) and generate a
   never-expiring token from it. Paste both values on this site's
   **Connect WhatsApp** page and save.
5. On the same page you will see the **webhook URL** and a **verify token**.
   In Meta, go to WhatsApp → Configuration → Webhook, paste the callback URL
   and verify token, click **Verify and save**, then subscribe to the
   **messages** webhook field.
6. Optionally paste the **app secret** (App Dashboard → Settings → Basic)
   on the Connect page — the webhook then verifies Meta's signature on every
   delivery. Without it the check is skipped and a note is written to
   `webhook.log`.
7. Send a message to the number from another phone. The dashboard should show
   the conversation and the auto-reply.

### ⚠️ Important — read before connecting a real number

Connecting a number to Meta's Cloud API **moves it off the WhatsApp phone
app**: that number can no longer be used in the app while it is connected
here. Use Meta's free test number first, or a spare number.

### Adding a real number later

In Meta's App Dashboard → WhatsApp → API Setup, click **Add phone number**
and follow the verification (the number must be able to receive an SMS/voice
call). Then update the Phone Number ID + token on the Connect page.

## Testing

- `php -l` on every file (all clean).
- `php tests/test_reply_logic.php` — 31 checks covering every reply rule,
  FAQ matching, group guard, signature verification, the Graph send payload,
  and a full new-chat → greeting → follow-up-waits flow. All pass.
- Full end-to-end run against MariaDB + PHP's built-in server: install,
  signup, connect, webhook GET verification (good + bad token), webhook POST
  (messages stored, Graph send attempted), dashboard (settings, FAQ,
  toggle, chat history, manual reply), CSRF rejection, logout — 29/29 pass.

## Notes / limitations

- **No live Meta round-trip has been tested** — that needs deployment plus a
  real Meta app, number and token. The webhook logic, signature check and
  Graph calls are implemented and unit-tested with a fake HTTP client, but
  the first real verification should be done right after deploy (Meta's
  "Verify and save" plus one test message).
- The owner can only reply from the **dashboard** (or another API client):
  once a number is on the Cloud API the phone app cannot be used for it, and
  messages sent from other tools are not visible to the webhook, so the
  "owner replied recently" check only sees replies sent through this site.
- `webhook.log` (in the site folder) records metadata only — never message
  text. Delete it any time; `.htaccess` blocks web access to it.
- One WhatsApp account per user in v1 (enforced by a unique `user_id`).
  Meta's free tier is 1,000 conversations/month per number; past that, Meta
  charges per conversation — this site does not track that limit, so keep an
  eye on usage in Meta's dashboard.
