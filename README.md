# Сайт «Доктор Маркетплейс»

- `content/` — всё, что правится в админке (`/admin`): контакты, тексты, цены, кейсы, новости, документы, страницы-конструктор.
- `src/` — шаблоны, стили, скрипты, иконки, картинки, сама админка (`src/admin`).
- `build.py` — сборка: `python3 build.py` → готовый сайт в `site/` (не хранится в репозитории).
- `.github/workflows/pages.yml` — после каждого изменения сайт собирается и публикуется на GitHub Pages и (если настроен) на свой хостинг.

Свой домен на хостинге (рег.ру): сборка `SITE_BASE=/ SITE_URL=https://домен python3 build.py` (кладёт в `site/` ещё и `.htaccess`), выкладка — задача `hosting` в `pages.yml` (rsync по SSH). Включается переменными репозитория `SITE_URL`, `DEPLOY_HOST`, `DEPLOY_USER`, `DEPLOY_PATH`, `DEPLOY_KNOWN_HOSTS` и секретом `DEPLOY_SSH_KEY`; `SITE_INDEX=1` открывает сайт поисковикам, `PAGES_REDIRECT=1` превращает копию на GitHub Pages в переадресацию на домен. Репозиторий и админка остаются те же (`repo` в `src/admin/config.yml` не менять, адреса сайта подставляет `build.py`).
