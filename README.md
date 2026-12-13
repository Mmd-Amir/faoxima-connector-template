<p align="center">
  <img src="assets/connector-banner.png" alt="کانکتور فاکسیما، نمونهٔ اتصال پنل با نصب‌کننده و مدیریت تحت وب" width="920">
</p>

<h1 align="center">نمونهٔ کانکتور فاکسیما</h1>
<p align="center">نمونهٔ اتصال یک پنل وایرگارد به فاکسیما، با نصاب مرورگری و پنل مدیریت فارسی</p>

## ⚠️ این بسته نمونه است و برای اتصال مستقیم به پنل شما آماده نیست

> [!IMPORTANT]
> **فایل‌های این مخزن یک نمونهٔ وایرگارد هستند. قبل از نصب و اتصال به فاکسیما، درایور و تنظیمات باید با API پنل شما تطبیق داده شوند.**
>
> **پوشهٔ نمونه، [پرامپت آماده](AI-PROMPT.md) و مستندات API پنل خودتان را با هم به دستیار کدنویسی بدهید. خروجی تکمیل‌شدهٔ همان پنل را روی هاست نصب کنید.**


<p align="center">
  <a href="https://github.com/Mmd-Amir/faoxima-connector-template/archive/refs/heads/main.zip"><img src="https://img.shields.io/badge/Download-ZIP-7C4DFF?style=for-the-badge&amp;logo=github&amp;logoColor=white" alt="دانلود ZIP"></a>
  <a href="AI-PROMPT.md"><img src="https://img.shields.io/badge/AI-Implementation%20Prompt-6644BB?style=for-the-badge" alt="پرامپت آمادهٔ پیاده‌سازی"></a>
  <a href="https://mmd-amir.github.io/faoxima-docs/panel-api.html"><img src="https://img.shields.io/badge/Docs-Connector%20API-4F46A5?style=for-the-badge&amp;logo=gitbook&amp;logoColor=white" alt="مستندات کانکتور"></a>
</p>

<p align="center">
  <img src="https://img.shields.io/badge/PHP-8.2%2B-777BB4?style=flat-square&amp;logo=php&amp;logoColor=white" alt="PHP 8.2 یا بالاتر">
  <img src="https://img.shields.io/badge/Connector-v1-8B5CF6?style=flat-square" alt="قرارداد کانکتور نسخهٔ ۱">
  <a href="LICENSE"><img src="https://img.shields.io/badge/License-GPL--3.0-357A52?style=flat-square" alt="مجوز GPL 3.0"></a>
</p>

---

## 🧩 ۱. کانکتور پنل خودت رو بساز

[ZIP رو دانلود کن](https://github.com/Mmd-Amir/faoxima-connector-template/archive/refs/heads/main.zip) و استخراج کن. **پوشهٔ نمونه، [پرامپت آماده](AI-PROMPT.md) و مستندات API پنل خودت** رو با هم به دستیار کدنویسی بده تا بخش اتصال به پنل رو تطبیق بده. خروجیِ تطبیق‌داده‌شده رو روی هاست نصب کن.

> [!IMPORTANT]
> رمز پنل، رمز دیتابیس و کلید کانکتور رو در پرامپت ننویس. این مقادیر رو در نصاب یا ربات، در محل مشخص‌شده، وارد کن.

## 🖥️ ۲. روی هاست نصب کن

۱. در cPanel، HTTPS دامنه رو فعال کن. PHP 8.2 یا بالاتر با افزونه‌های PDO MySQL، cURL، mbstring و OpenSSL لازمه. در **MySQL Databases** یک دیتابیس و کاربر بساز و دسترسی همون دیتابیس رو به کاربر بده.

۲. در **File Manager** چیدمان زیر رو بساز. اگر دامنهٔ اضافه داری، چهار پوشهٔ عمومی رو داخل ریشهٔ وب همون دامنه بذار. فایل‌های مخفی `.htaccess` هم همراه پوشه‌ها منتقل بشن.

```text
/home/USER/
├── faoxima-app/
└── public_html/
    ├── faoxima/
    ├── faoxima-setup/
    ├── faoxima-admin/
    └── faoxima-ui/
```

۳. آدرس زیر رو با دامنهٔ هاست خودت باز کن. در File Manager، کد رو از `faoxima-app/setup-code.txt` بردار و در صفحهٔ ورود نصاب بزن.

```text
https://connector.example.org/faoxima-setup/
```

### داخل نصاب چی وارد کنم؟

| بخش | مقدار مورد نیاز |
| --- | --- |
| دیتابیس | نام کامل دیتابیس، نام کاربر و رمز کاربر از cPanel. هاست معمولاً `localhost` است. پورت اختیاری رو خالی بذار، مگر هاست مقدار دیگری داده باشه. |
| اتصال به پنل | آدرس **پنل مقصد** و اطلاعات دسترسی API همون پنل. دامنهٔ اشتراک اختیاریه. اگر جداست، فقط دامنهٔ HTTPS اشتراک رو وارد کن. |
| تنظیمات و پلن | مسیر API روی `/faoxima/v1` باشه. یک شناسهٔ پلن مثل `wireguard` و نام نمایشی دلخواه وارد کن. |
| پایان نصب | کلید کانکتور و نام کاربری و رمز مدیر رو ذخیره کن. روی **قفل نصب‌کننده و ورود به مدیریت** بزن. برای ورودهای بعدی از `/faoxima-admin/` استفاده کن. |

## 🔗 ۳. در ربات فاکسیما وصل کن

از **مدیریت → افزودن پنل → کانکتور عمومی** برو. آدرس **هاست کانکتور** رو با `/faoxima/v1` وارد کن و **کلید کانکتور** ساخته‌شده در نصاب رو بده. شناسهٔ پلن رو روی محصول بذار و یک بار اتصال و ساخت سرویس رو تست کن.

```text
https://connector.example.org/faoxima/v1
```

[مجوز نمونه](LICENSE)
