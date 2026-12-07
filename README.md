# Laravel API Generator

Package Composer untuk membuat struktur fitur API Laravel secara interaktif.

## Persyaratan

- PHP `^8.2`
<<<<<<< HEAD
- Laravel 11 atau 12
=======
- Laravel 11, 12, atau 13 (Laravel 13 memerlukan PHP `^8.3`)
>>>>>>> 1396b9d (feat: initial release of make:fitur-api generator)

## Instalasi

```bash
composer require arbp/laravel-api-generator
```

Laravel akan menemukan `ApiGeneratorServiceProvider` secara otomatis melalui package discovery.

## Penggunaan

Jalankan generator dari direktori aplikasi Laravel:

```bash
php artisan make:fitur-api
```

Ikuti prompt untuk memilih nama fitur dan jenis generator:

- **CRUD**: membuat model, migration, controller, form request, API resource, dan route. Generator meminta primary key, kolom, tipe data, kolom yang di-hash, serta validasi.
- **Login**: membuat endpoint login. Anda dapat menggunakan `App\Models\User` yang sudah ada atau membuat model login baru. Jika menggunakan model `User`, migration baru tidak dibuat.
- **Non-CRUD / Manual Method**: membuat satu method dan route dengan HTTP method serta URI yang dipilih. Perilaku method dapat disesuaikan melalui prompt.

Untuk controller, Anda dapat membuat controller baru atau menambahkan method ke controller yang sudah ada. Route CRUD menggunakan middleware `auth:sanctum`; endpoint login dibuat sebagai endpoint publik.

Jika belum tersedia, command membuat `app/Traits/ApiResponse.php` dari stub package. File yang sudah ada tidak akan ditimpa.

Setelah membuat fitur CRUD dengan migration baru, jalankan migration sebelum menggunakan endpoint:

```bash
php artisan migrate
```

### Menghapus fitur

Untuk menghapus artefak fitur yang dibuat generator, jalankan:

```bash
php artisan make:fitur-api --delete
```

Pilih fitur lalu jawab prompt untuk menghapus model dan/atau tabel. Menghapus tabel akan menghapus seluruh datanya; pastikan Anda memilihnya hanya jika memang diinginkan.

## Lisensi

MIT