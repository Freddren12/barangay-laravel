# Start Barangay Tambongan on Android and iPhone

Use these steps whenever you want to access the portal from a phone. The Laravel website stays on this PC, and the phone connects to it over the same Wi-Fi network.

## 1. Start the portal on the PC

1. Connect the PC and phone to the same Wi-Fi network.
2. Open `C:\xampp\htdocs\barangay-laravel` in File Explorer.
3. Double-click [START-BARANGAY.bat](C:/xampp/htdocs/barangay-laravel/START-BARANGAY.bat). It starts Laravel and prints the PC's phone-access address.
4. Keep the black server window open while using the portal. The portal is also available on the PC at `http://localhost:8000`.

The current Laravel configuration uses SQLite, so MySQL does not need to be started for this system. Apache is not needed when using `php artisan serve`.

## 2. Find the PC's Wi-Fi address

1. Open a second Command Prompt window and run:

   ```powershell
   ipconfig
   ```

2. Under **Wireless LAN adapter Wi-Fi**, find **IPv4 Address**. It may look like `192.168.1.2`.
3. Use that address in the phone steps below. The PC's address can change after reconnecting to Wi-Fi, so check it again when the old address stops working.

## Android

1. For browser access, open Chrome and visit `http://<PC-IP>:8000`. Example: `http://192.168.1.2:8000`.
2. Sign in or register.
3. To add it to your Home Screen, use Chrome's menu and choose **Install app** or **Add to Home screen**, if shown.

The optional Android APK is at `android\app\build\outputs\apk\debug\app-debug.apk`. If using that app, enter the same `http://<PC-IP>:8000` address in its **Server** setting. For an Android emulator on the same PC, use `http://10.0.2.2:8000` instead.

## iPhone and iPad

1. Open **Safari** and visit `http://<PC-IP>:8000`. Example: `http://192.168.1.2:8000`.
2. Sign in or register to confirm the portal opens.
3. Tap **Share** → **Add to Home Screen**.
4. Enable **Open as Web App**, if shown, then tap **Add**.
5. Open **Tambongan** from the Home Screen when you want to use it.

If the PC's Wi-Fi address changes, open the new address in Safari and add that site to the Home Screen again; remove the old shortcut if it no longer works.

## If the phone cannot connect

- Confirm the Laravel server terminal is still open and says it is serving on `0.0.0.0:8000`.
- Confirm the phone and PC are on the same Wi-Fi network, then check the PC's IPv4 address again with `ipconfig`.
- If Windows Firewall blocks the connection, open **PowerShell as Administrator** once and run this rule for the private network:

  ```powershell
  New-NetFirewallRule -DisplayName "Barangay Laravel phone access" -Direction Inbound -Action Allow -Protocol TCP -LocalPort 8000 -Profile Private
  ```

- Retry `http://<PC-IP>:8000` in the phone's browser.

To stop the Laravel server, return to its terminal and press **Ctrl+C**.
