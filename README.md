# Laravel API Generator

> Buat fondasi fitur API Laravel langsung dari terminal. Package ini membantu menyiapkan file CRUD, endpoint login, atau method API manual melalui command interaktif—tanpa harus membuat setiap file dari awal.

## Fitur utama

- **CRUD** — membuat model, migration, controller, form request, API resource, dan route.
- **Login** — membuat endpoint login, dengan pilihan memakai model `App\Models\User` yang sudah ada atau membuat model baru.
- **Method manual** — menambahkan endpoint dengan HTTP method dan URI yang Anda pilih.
- **Controller fleksibel** — membuat controller baru atau menambahkan method ke controller yang sudah ada.
- **ApiResponse otomatis** — membuat `app/Traits/ApiResponse.php` dari stub package bila file belum ada; file yang sudah ada tidak akan ditimpa.

## Persyaratan

| Komponen | Versi |
| --- | --- |
| PHP | `^8.2` |
| Laravel | 11, 12, atau 13 |

> Laravel 13 memerlukan PHP `^8.3`.

## Instalasi

Jalankan dari direktori project Laravel:

```bash
composer require arbp/laravel-api-generator
```

Laravel mendaftarkan service provider package secara otomatis melalui Composer package discovery.

## Mulai membuat API

Jalankan command berikut:

```bash
php artisan make:fitur-api
```

Jawab prompt interaktif untuk memilih nama fitur dan jenis generator. Untuk CRUD, generator juga meminta informasi seperti kolom, tipe data, primary key, hashing, dan validasi.

### Jenis generator

- **CRUD** membuat file dasar untuk operasi data. Route CRUD menggunakan middleware `auth:sanctum`; pastikan autentikasi Sanctum sudah tersedia di aplikasi jika endpoint tersebut akan digunakan.
- **Login** membuat endpoint publik. Jika menggunakan model `User` yang sudah ada, migration model baru tidak dibuat.
- **Manual method** membuat satu method dan route berdasarkan HTTP method serta URI pilihan Anda.

Setelah membuat CRUD yang memiliki migration baru, jalankan migration:

```bash
php artisan migrate
```

## Menghapus fitur

Untuk memulai proses penghapusan, jalankan:

```bash
php artisan make:fitur-api --delete
```

Pilih fitur dan ikuti prompt untuk menentukan file atau tabel yang akan dihapus. Menghapus tabel akan menghapus seluruh datanya, jadi pastikan pilihan Anda sudah benar sebelum melanjutkan.

## Lisensi

MIT