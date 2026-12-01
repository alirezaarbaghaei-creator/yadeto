# راه‌اندازی سرور گوینده فارسی (Cilla Persian TTS) روی `https://sound.yadeto.site/`

اپلیکیشن یادتو به‌صورت پیش‌فرض به آدرس زیر متصل است:
`https://sound.yadeto.site/api/tts/stream`

## مراحل نصب روی هاست پایتون (cPanel / DirectAdmin)
1. وارد ترمینال هاست یا پوشه ساب‌دامین `sound.yadeto.site` شوید و فایل‌های مخزن اصلی را دریافت کنید:
   ```bash
   git clone https://github.com/mYb-studio/cilla-persian-tts.git .
   ```
2. فایل `passenger_wsgi.py` موجود در همین پوشه (`cilla-tts-server/passenger_wsgi.py`) را کنار `server.py` کپی کنید.
3. پکیج‌ها را در محیط مجازی (venv) پایتون هاست نصب کنید:
   ```bash
   pip install -r requirements.txt a2wsgi
   ```
4. در بخش **Setup Python App** هاست:
   - **Application root:** مسیر پوشه پروژه
   - **Application URL:** `sound.yadeto.site`
   - **Application startup file:** `passenger_wsgi.py`
   - **Application Entry point:** `application`
   - دکمه **Restart** را بزنید.

## راه‌اندازی روی سرور مجازی (VPS + Nginx / Apache)
```bash
git clone https://github.com/mYb-studio/cilla-persian-tts.git /opt/cilla-tts
cd /opt/cilla-tts
python3 -m venv venv && source venv/bin/activate
pip install -r requirements.txt
uvicorn server:app --host 127.0.0.1 --port 8000
```
و در Nginx دامنه `sound.yadeto.site` را به `http://127.0.0.1:8000` پروکسی کنید (`proxy_pass http://127.0.0.1:8000;`).

## تست سلامت سرویس
پس از اجرا، باز کردن آدرس زیر باید خروجی JSON با `"status": "online"` بدهد:
`https://sound.yadeto.site/api/status`
