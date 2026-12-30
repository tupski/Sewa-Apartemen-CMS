# Audit SEO Artivo CMS v1.3.0

Basis `a5b7a52` dari main. Audit kode dan fixture SQLite menindaklanjuti laporan dua tenant. Tidak ada akses ke data privat tenant, perubahan produksi, migrasi, pergantian route, atau perubahan kalkulasi booking. Instalasi dan marker tetap di luar perubahan.

## Temuan dan keputusan

| Area | Penyebab | Perbaikan dan batas |
| --- | --- | --- |
| Tarif | Minimum seluruh durasi dan hari dilabeli per malam. Jalur OG menambahkan harga lagi setelah override. | Pertahankan kunci durasi dari pemilihan harga tampilan hari ini, termasuk aturan akhir pekan dan fallback. Deskripsi otomatis memakai satu tarif dasar IDR. Template dapat memakai `:price:duration`. Harga transaksi tetap ditentukan layanan booking. |
| Metadata | Judul menjanjikan harga murah, deskripsi mengasumsikan tipe sewa, pemotongan buta, gambar utama menimpa OG, ukuran OG selalu 1200×630, beranda melewatkan setting SEO. | Judul netral, kalimat harga utuh, preferensi batas kalimat lalu kata untuk teks panjang. Override per entitas mengungguli template. OG dan Twitter mengikuti konfigurasi. Beranda memakai override sistem lalu `meta_description` lalu `site_description`. |
| Entitas | Dua pembuat breadcrumb. Product dan AggregateOffer merangkum tarif malam sementara Offer memakai minimum lintas durasi. Tidak ada pencarian stok bertanggal saat render. | Satu BreadcrumbList, RealEstateListing sebagai halaman, lokasi pada Place atau VacationRental terkait. Hilangkan Product, Offer sewa, AggregateOffer dan InStock. OfferCatalog promosi tetap terpisah. Tampilkan kapasitas yang tersimpan. Minimal delapan URL foto berbeda, nama, koordinat dalam rentang dan kapasitas positif untuk VacationRental. |
| Indeks | Cache 24 jam tidak mengikuti jadwal publikasi, perubahan morph atau cache HTTP. Detail artikel hanya memeriksa status. Sitemap tidak membaca noindex/canonical dan menyalin lastmod beranda ke kontak/promosi. | Scope publikasi juga berlaku pada detail. Kedua indeks memakai relasi SEO eager-loaded, invalidasi tulis, validasi ulang HTTP dan kedaluwarsa saat publikasi berikutnya. Lastmod kontak/promosi dihilangkan. Detail masih berdasarkan updated_at. Perubahan administratif yang menyentuh timestamp dapat menggeser tanggal, sedangkan relasi tanpa touch dapat terlewat. |
| Penelusuran | Halaman 2 menunjuk halaman pertama, filter dan hasil kosong rentan duplikasi. | Pagination memakai URL sendiri bila tidak ada canonical eksplisit. Filter katalog dan arsip kosong tanpa deskripsi memakai noindex, follow. Saran pencarian JSON noindex. Robots, kebijakan bot, sitemap gambar dan IndexNow tetap tersedia. |
| Visual | Alt kategori dipakai mentah. | Konteks properti pada beranda, kartu, galeri dan lightbox. Deskripsi khusus tetap utuh. Pertahankan dimensi intrinsik, ubin object-cover, preload LCP, lazy load sekunder dan srcset AVIF/WebP bila varian tersedia. |
| Lokal dan editorial | Profil lama hanya mengulang nama, byline tidak tertaut. Kontak mengasumsikan negara dan bahasa layanan. | Organization dengan kontak dan tautan valid secara format. Profil memakai kategori dari artikel terbit, jumlah, brand dan tautan. Nama penulis tertaut dan ID Person konsisten. Tidak mengasumsikan LocalBusiness, keahlian, rating atau review. |
| Landing lokasi | Katalog sudah punya H1 dan H2 filter. Blog memiliki template arsip, deskripsi kategori/tag, pemetaan tag ke kota dan tautan pillar/cluster. | Gunakan deskripsi tag unik dan `config/blog.php` untuk kota relevan. Pertahankan URL lama. Hindari membuat halaman lokasi secara massal. |

## Contoh ringkas

Fixture ilustratif dengan tarif tiga jam Rp 150.000 dan malam Rp 350.000. Potongan berikut menghilangkan atribut lain.

Sebelum

```text
Mulai dari Rp 150.000. Sewa apartemen harian & transit Contoh di Kota. Mulai dari Rp 150.000 per malam.
{"@type":"Offer","price":150000,"priceCurrency":"IDR","availability":"https://schema.org/InStock"}
```

Sesudah

```text
Sewa apartemen Contoh di Kota. Mulai dari Rp 150.000/3 jam.
{"@type":"RealEstateListing","@id":"https://example.org/u#listing","breadcrumb":{"@id":"https://example.org/u#breadcrumb"},"mainEntity":{"@id":"https://example.org/u#vacation-rental"}}
```

Tanpa transit, contoh tarif malam menghasilkan `Rp 350.000/malam`. Relasi VacationRental hanya muncul bila data pendukung cukup.

## Pemeriksaan manual tenant

- Kakarama perlu menelusuri referensi Lya Rooms dan Amora Stay. BSD perlu mengonfirmasi Moza Property. Periksa `site_name`, nama aplikasi cadangan, `site_description`, `site_tagline`, `meta_description`, logo, gambar sosial, hero, blok halaman dan isi artikel.
- Periksa System Pages terutama home dan properties.show, lalu `seo_metadata.meta_title`, `meta_description`, `open_graph`, `twitter`, `canonical_url` dan `index_status` tiap entitas. Perbaiki satuan literal pada template custom secara manual. Jangan menyamakan canonical dua domain hanya karena propertinya sama.
- Cocokkan `unit_types`, `prices`, `weekend_days`, `max_guests`, koordinat, alamat, waktu check-in/out, relasi amenities dan teks fasilitas parkir gratis/berbayar. Periksa `media.alt`, kategori foto, `users.name`, `contact_address`, `contact_phone`, `whatsapp_default`, `contact_email` dan `social_*`. Identitas dan kebenaran alamat memerlukan konfirmasi pengelola.

## Verifikasi

- Hasil akhir 758/769 dengan 2.793 assertion. Daftar nama 11 tes yang gagal atau error identik dengan baseline.
- PHPUnit dengan ekstensi SQLite, GD dan intl untuk proses tes. Baseline 755/766. Tujuh kegagalan dan empat error awal pada BinaryDiscoveryTest (3), BlogRelatedPostsTest (3), ListingUxTest (1) dan GitPostUpdateTest (4).
- 193 tes terarah lulus dengan 823 assertion. JS 15/15. Build Vite terisolasi berhasil setelah pemasangan dependensi Font Awesome dari lockfile. CSS 40,73 kB dan JS 51,60 kB gzip untuk bundel app. Angka ini tidak mencakup media atau mengukur performa pengguna mobile.
- Tes mem-parsing blok JSON-LD halaman publik dan memeriksa ID serta relasi penting. Pemeriksaan istilah pada kosakata Schema.org dan tinjauan dokumentasi tidak menggantikan validasi halaman live. Lihat [RealEstateListing](https://schema.org/RealEstateListing), [VacationRental](https://developers.google.com/search/docs/appearance/structured-data/vacation-rental), [Breadcrumb](https://developers.google.com/search/docs/appearance/structured-data/breadcrumb), [Organization](https://developers.google.com/search/docs/appearance/structured-data/organization), [Article](https://developers.google.com/search/docs/appearance/structured-data/article) dan [sitemap](https://developers.google.com/search/docs/crawling-indexing/sitemaps/build-sitemap).

## Staging dan rollback

1. Gunakan salinan staging per tenant, cache terisolasi dan debug publik nonaktif. Bersihkan cache aplikasi dan CDN terkait setelah rilis. Pastikan marker instalasi tetap ada.
2. Bandingkan HTML awal dan navigasi Turbo beranda, katalog, detail, artikel, profil, kategori, tag, kontak dan promosi. Uji bahasa, pagination, filter, tarif akhir pekan, tanpa harga, override dan canonical.
3. Jalankan Schema Markup Validator dan Rich Results Test. Verifikasi foto kamar tidur, kamar mandi dan area bersama, presisi koordinat minimal lima desimal serta akses integrasi Google. Tidak ada jaminan rich result.
4. Uji simpan, jadwal, noindex, draft dan penghapusan pada fixture staging. Periksa robots, llms, sitemap gambar, tanggal, cache, IndexNow bila aktif dan akses installer. Bandingkan Lighthouse mobile sebelum/sesudah pada perangkat, gambar dan kondisi cache setara. Pantau Search Console setelah persetujuan rilis.
5. Untuk rollback, gunakan artefak dan kode versi sebelumnya, bangun ulang cache versi tersebut dan purge CDN terkait. Tidak perlu rollback database atau menyentuh marker instalasi.

## File terdampak

- `app/Http/Controllers/AuthorController.php`
- `app/Http/Controllers/BlogController.php`
- `app/Http/Controllers/ContactController.php`
- `app/Http/Controllers/HomeController.php`
- `app/Http/Controllers/PropertyController.php`
- `app/Http/Controllers/SearchController.php`
- `app/Http/Controllers/SeoController.php`
- `app/Models/Post.php`
- `app/Models/Property.php`
- `app/Models/SeoMetadata.php`
- `app/Services/LlmsTxtService.php`
- `app/Services/SchemaService.php`
- `app/Services/SeoService.php`
- `app/Services/SettingsService.php`
- `app/Services/SitemapService.php`
- `lang/en.json`
- `lang/id.json`
- `resources/views/admin/pages/system-seo.blade.php`
- `resources/views/blog/author.blade.php`
- `resources/views/blog/show.blade.php`
- `resources/views/home.blade.php`
- `resources/views/layouts/frontend.blade.php`
- `resources/views/properties/_card.blade.php`
- `resources/views/properties/show.blade.php`
- `tests/Feature/AccessibilityTest.php`
- `tests/Feature/SeoFase1Test.php`
- `tests/Feature/SeoOverrideTest.php`
- `tests/Feature/SeoRichResultsTest.php`
- `tests/Feature/SeoTest.php`
- `tests/Unit/ServicesTest.php`
