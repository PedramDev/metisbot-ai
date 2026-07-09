# MetisBot AI Connector - WordPress.org SVN Layout

This package is arranged for the WordPress.org plugin repository:

```text
assets/
  banner-772x250.png
  banner-1544x500.png
  icon-128x128.png
  icon-256x256.png
  screenshot-1.png ... screenshot-7.png
trunk/
  metisbot-ai.php
  readme.txt
  includes/
  languages/
  ...
```

Replace the placeholder images inside `assets/` before committing to WordPress.org SVN.

Do not put the plugin code inside an extra folder under `trunk/`. The main plugin file and `readme.txt` should be directly inside `trunk/`.
