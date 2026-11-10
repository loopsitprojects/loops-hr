# Google Authentication (Login) Setup Guide

This guide explains how to configure and use Google Sign-In for LoopsHR.

---

## 1. Google Cloud Console Setup

1. Open the [Google Cloud Console](https://console.cloud.google.com).
2. Select your project (the same project can be used for both Calendar and Login, or a separate project).
3. Under **APIs & Services** → **OAuth consent screen**:
   - Ensure User Type is selected (**Internal** for Google Workspace orgs or **External** with test users added).
   - Ensure Scopes include:
     - `.../auth/userinfo.email`
     - `.../auth/userinfo.profile`
     - `openid`
4. Under **APIs & Services** → **Credentials**:
   - Click your Web Application OAuth 2.0 Client ID (or click **Create Credentials** → **OAuth Client ID** → **Web Application**).
   - Under **Authorized redirect URIs**, add:
     - Local development:
       - `http://localhost:8000/auth/google/callback`
       - `http://127.0.0.1:8000/auth/google/callback`
     - Production:
       - `https://your-domain.com/auth/google/callback`
   - Click **Save**.

---

## 2. Environment Variables (.env)

Add or update the following in your `.env` file:

```env
# Google OAuth Credentials
GOOGLE_CLIENT_ID=your-google-client-id.apps.googleusercontent.com
GOOGLE_CLIENT_SECRET=your-google-client-secret
GOOGLE_AUTH_REDIRECT_URI="${APP_URL}/auth/google/callback"

# Optional: Auto-create account if email not found in DB (default: true)
GOOGLE_AUTH_AUTO_REGISTER=true

# Optional: Restrict logins only to specific domains (comma-separated, leave blank to allow all)
GOOGLE_AUTH_ALLOWED_DOMAINS=loopsintegrated.com,loopshr.com

# Optional: Default role assigned to newly auto-registered Google users
# Options: 'Super Admin', 'HR Admin', 'Operations Manager', 'Managers', 'Head of Department'
GOOGLE_AUTH_DEFAULT_ROLE=
```

> **Fallback Note:** If `GOOGLE_CLIENT_ID` is not set in `.env`, the system will automatically check if `storage/app/google-oauth-credentials.json` exists and read the `client_id` and `client_secret` from it.

---

## 3. How Authentication Works

1. **Sign-In with Google**:
   - On the `/login` screen, users click **Sign in with Google**.
   - They authenticate with Google and grant profile/email permissions.

2. **Matching & Linking**:
   - **Existing User by Google ID or Email**: If a user exists in the `users` table with the same email or Google ID, their account is linked with their `google_id` and Google avatar, and they are logged in immediately.
   - **New User**: If no user matches the email:
     - If `GOOGLE_AUTH_AUTO_REGISTER=true` (default), a new user account is automatically created and authenticated.
     - If `GOOGLE_AUTH_AUTO_REGISTER=false`, the user is redirected back to the login page with a notice to contact an administrator.

3. **Domain Restriction**:
   - If `GOOGLE_AUTH_ALLOWED_DOMAINS` is set, any Google account from an unlisted domain will be denied with a clear warning.

4. **Maintenance Mode**:
   - If the system is undergoing maintenance mode, only Super Admins are permitted to complete login via Google.

5. **Profile Account Linking**:
   - Logged-in users can view their Google connection status in their **Profile** settings (`/profile`) and link or re-sync their Google account.

