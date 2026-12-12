# MetisBot AI Connector - WordPress.org release

The git `trunk/` folder is the plugin source **plus its test suite** (`trunk/tests/`). Never copy git `trunk/` into
WordPress.org SVN as it is: the SVN `trunk/` must hold exactly the files of the built ZIP.

1. Build and verify the ZIP (checks the SHA-256 manifest, leaves out `tests/`):

   ```powershell
   pwsh -File tools\Build-PluginZip.ps1
   ```

2. Stage it into a local SVN checkout of `https://plugins.svn.wordpress.org/<slug>/` (no commit, no network):

   ```powershell
   pwsh -File tools\Stage-WPOrgSvn.ps1 -SvnDir C:\svn\metisbot-ai [-IncludeAssets]
   ```

3. Commit `trunk/` (and `assets/`), then copy `trunk/` to `tags/<version>/` and commit again. The script prints the
   TortoiseSVN and `svn` command-line steps. `Stable tag` in `readme.txt` must name that tag.

SVN layout:

```text
assets/   banner-772x250.png, banner-1544x500.png, icon-128x128.png, icon-256x256.png, screenshot-1.png ...
          + Persian variants banner-*-fa_IR.png, screenshot-N-fa_IR.png (not in trunk)
trunk/    metisbot-ai.php, readme.txt, changelog.txt, includes/, languages/, assets/ (admin.css, admin.js) ...
tags/     2.3.1/ ...
```

`assets/` holds the approved listing images (2.3.2): English as the default files and Persian as `-fa_IR` variants; see
`assets/README-ASSETS.md`. `Stage-WPOrgSvn.ps1 -IncludeAssets` copies them, including `-fa_IR` / `-rtl` variants, and refuses the
old placeholder images. Sizes: banners 772x250 and 1544x500 (max 4 MB), icons 128x128 and 256x256 (max 1 MB), screenshots
1280x800 suggested (max 10 MB), one `screenshot-N` per caption line in `readme.txt`.
