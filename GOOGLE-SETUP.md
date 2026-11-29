# Turn on "Continue with Google"

The code is already in the project. You only need a free Google **Client ID**, pasted in **one place**: `config.php`.

## 1. Create the Client ID (about 5 minutes)

1. Go to https://console.cloud.google.com/ and sign in with any Google account.
2. Top bar → project picker → **New Project** → name it `CoWorkSpace` → **Create**.
3. Menu → **APIs & Services** → **OAuth consent screen** (may be called **Google Auth Platform**).
   - User type: **External** → fill in app name, your email (support + developer) → Save.
   - While the app is in **Testing**, go to **Audience / Test users** and add the Gmail addresses that will sign in (including yours). Only those can log in until you publish the app.
4. **APIs & Services → Credentials → Create credentials → OAuth client ID**.
   - Application type: **Web application**.
   - **Authorized JavaScript origins** → Add URI:
     - `http://localhost`
     - `http://localhost:8080` (only if your XAMPP uses port 8080; the port must match the address bar)
     - later, your real domain, e.g. `https://yourdomain.com`
   - Leave **Authorized redirect URIs** empty (not needed for this button).
   - **Create**, then copy the **Client ID**.

## 2. Paste it into `config.php`

```php
'google_client_id' => '123456789-abcdefg.apps.googleusercontent.com',
```

Save, then open the site through `http://localhost/CoworkSpace/` (not by double-clicking the file) and press Ctrl+F5.
The grey button becomes the real Google button.

## How it works

1. The page asks `api/auth/google_config.php` for the Client ID and loads Google's sign-in button.
2. After the person picks an account, Google gives the browser a signed ID token.
3. The page sends it to `api/auth/google.php`, which asks Google to verify it, checks it was made for **your** Client ID, and that the email is verified.
4. If the email is new, an account is created (`provider = google`). If it already exists (Gmail dots and +tags are treated as the same address), that account is used.
5. The server returns the same login token as normal log in.

## Troubleshooting

| Message | Fix |
|---|---|
| Button still says "not set up yet" | Client ID is empty in `config.php`, or you have not refreshed (Ctrl+F5). |
| Google popup says `origin_mismatch` / "Not a valid origin" | The address in your browser bar is missing from **Authorized JavaScript origins** (check `http` vs `https` and the port). Changes can take a few minutes. |
| "Access blocked: app has not completed verification" | Add your Gmail under **Test users** in the consent screen. |
| "The server could not reach Google" | XAMPP cannot verify Google's SSL certificate. In `C:\xampp\php\php.ini` set `curl.cainfo` and `openssl.cafile` to a CA bundle (XAMPP includes `C:\xampp\apache\bin\curl-ca-bundle.crt`), make sure `extension=curl` is enabled, and restart Apache. |
| "Google sign-in failed" | The Client ID in `config.php` is different from the one the button used, or the token expired. Try again. |
