# Barangay Tambongan Android app

This Android app wraps the Laravel portal in a native WebView. Residents and officials use the same pages and accounts as the website. It includes server-address setup, persistent login cookies, file upload support, a progress indicator, and a retry screen when the PC or Wi-Fi is unavailable.

## Connect a phone to XAMPP

1. Start Apache and MySQL in the XAMPP Control Panel and confirm that the Laravel site opens on the PC.
2. Put the phone and PC on the same Wi-Fi network.
3. Run `ipconfig` on the PC and note its IPv4 address.
4. In the app's **Server** setting, enter the website address using that IP, for example `http://192.168.1.10/barangay-laravel/public`. If using Laravel's dev server, start it with `php artisan serve --host=0.0.0.0 --port=8000`, then enter `http://192.168.1.10:8000`.
5. If Windows Firewall asks, allow Apache/PHP on the private network.

For an Android emulator, use `http://10.0.2.2:8000` when Laravel runs with `php artisan serve` on the development PC. The app offers this as the emulator default at first launch.

The app connects to the Laravel server over the local network. Keep the XAMPP PC running while using the app. For public internet access, configure a real HTTPS domain before exposing the site outside the local network.

## Build the APK

To install the supplied debug APK, copy `app/build/outputs/apk/debug/app-debug.apk` to the phone and open it. Android may ask you to allow installs from that file app.

To rebuild, open this `android` folder in Android Studio, sync Gradle, then choose **Build > Build APK(s)**. The APK is written to `app/build/outputs/apk/debug/app-debug.apk`. This project uses Android Gradle Plugin 8.13.2, Gradle 8.13, JDK 17, and Android SDK platform 36.
