# Installing RENCILLE Inventory

For the person who installs the system on the shop's computer. It takes about 10 minutes.
Daily use is explained in `USER-GUIDE.md`, in the same folder.

## What you need

- A Windows 10 or 11 computer with **XAMPP** installed in `C:\xampp`. Tested with PHP 8.5.12 and **MariaDB 10.11.16**.
  MariaDB 10.11 is the only tested database server, and setup refuses any other version. MySQL 8 has not been verified.
- Google Chrome or Microsoft Edge.
- The file **`RENCILLE_INVENTORY_DEPLOYMENT.zip`**. No internet connection is needed.

## 1. Copy the files

1. Right-click the ZIP file → **Properties**. If there is an **Unblock** box at the bottom, tick it and press **OK**.
   (Windows adds this mark to downloaded files and would otherwise warn you about `setup.bat`.)
2. Right-click the ZIP file → **Extract All…**
3. Copy the folder **`rencille`** into `C:\xampp\htdocs`. The result must be `C:\xampp\htdocs\rencille`, with
   `index.php` directly inside it.

## 2. Set up the database

1. Open the **XAMPP Control Panel** and press **Start** next to **MySQL**.
2. Double-click **`C:\xampp\htdocs\rencille\tools\setup.bat`**.
   - If MariaDB's `root` account has a password, setup asks for it. The password is not saved anywhere, and you can
     see it while you type.
   - Setup creates `app\config.php` with two new random passwords, the database `rencille`, its two accounts
     (`rencille_app` for daily use, `rencille_maint` for setup and restore), the tables, the rules that protect item
     codes, and the starting categories. Then it checks everything. Other databases and accounts are not changed.
3. The window must end with
   **`READY: database 'rencille' is installed and verified.`** and **`Setup finished successfully.`**

You can run `setup.bat` again at any time: it checks the installation and keeps your data.

| Setup says | What to do |
|---|---|
| `PHP was not found` | XAMPP is not in `C:\xampp`. Install it there. |
| `Cannot connect to MariaDB ...` | Start MySQL in the XAMPP Control Panel and run setup again. |
| `This database server ... has not been tested` | The computer does not use XAMPP's MariaDB 10.11. Setup refuses other servers on purpose. |
| `REFUSED: ...` (anything else) | Nothing was changed. The message says why. |
| `PROBLEMS FOUND:` | The database was installed, but a check failed. Keep the text of the window and report it. |
| `WARNING` about databases named `test` | Not a problem for RENCILLE. See "The XAMPP test databases" below. |

## 3. Create the administrator

1. In the XAMPP Control Panel, press **Start** next to **Apache**. If Windows asks whether Apache may use the network,
   you can press **Cancel**: the system is used on this computer only.
2. Open **http://localhost/rencille** in the browser.
3. The first visit opens **First-time setup**. Enter your full name, a username and a password (at least 8 characters),
   then press **Create administrator**. There is only one administrator. Once it exists, this page closes itself.
   Do this right after the installation, so that nobody else does it first.

## 4. Check the installation

- [ ] The dashboard opens, also after logging out and in again.
- [ ] **Settings → Check data** shows **Everything matches**.
- [ ] http://localhost/rencille/app/config.php shows **Access forbidden**. If it shows anything else, or an empty page,
      do not use the system yet: Apache is ignoring the system's protection rules (`AllowOverride All` is missing for
      `htdocs` in XAMPP's `httpd.conf`).
- [ ] **From a phone on the same Wi-Fi**, open `http://<the computer's IP address>/rencille` (the address is shown by
      `ipconfig` in a Command Prompt). It must be refused (**Access forbidden**, or no answer at all).
- [ ] **Settings → Business**: the shop's name, address and phone number are right. They are printed on the reports.
- [ ] **Backup & Restore → Create backup now → Download it**: the first backup exists, and a copy is on a flash drive.

## Starting the system every day

Start **MySQL** and **Apache** in the XAMPP Control Panel, then open http://localhost/rencille. To start both by
themselves, open **Config** (top right in the Control Panel), tick **Apache** and **MySQL** under *Autostart of modules*,
and put a shortcut to `C:\xampp\xampp-control.exe` in the Windows startup folder (`Win`+`R`, type `shell:startup`).

Before you turn off the computer, press **Stop** next to MySQL and wait until it has stopped.

## Moving to another computer

1. On the old computer: **Backup & Restore → Create backup now → Download it**. Copy the file to a flash drive.
2. On the new computer: do steps 1 to 3 above. Any administrator will do; it is replaced in the next step.
3. On the new computer: **Backup & Restore → Restore from a file**, choose the backup, type `RESTORE`.
4. Log in with the **old** computer's username and password. Check the data (**Settings → Check data**).
5. **Uploaded item pictures and expense receipts are not inside the backup file.** Copy the folders
   `storage\item-images` and `storage\receipts` from the old computer to the same place on the new one
   (`C:\xampp\htdocs\rencille\storage\item-images` and `...\storage\receipts`). Pictures from an image address
   need no copying.

Do not copy `app\config.php` or the database files themselves: every computer has its own passwords.

## Installing a newer version of the system

1. Make a backup and copy it off the computer.
2. Copy the `rencille` folder of the new ZIP over the old one and let Windows replace the files. Your
   `app\config.php`, backups and database are not in the ZIP, so they stay.
3. Double-click `tools\setup.bat`. It updates the database if necessary and checks it. When items exist, it makes a
   backup first. Version 0002 (item pictures) only adds two empty picture columns to the items table: every item,
   movement, price and cost record stays as it is. Version 0003 (expenses and cash outflow) only adds three new expense
   tables and the ten starting expense categories; nothing that exists is changed. Until setup has run, pages that need
   the new columns or tables show "Update needed" with this instruction.
4. Restoring a backup made **before** version 0003 brings back its data with an empty expense list (as it was then). The
   safety backup that every restore makes first still holds the expenses of the moment before.

## If something does not work

| What you see | What to do |
|---|---|
| **Not set up yet** | Run `tools\setup.bat` (step 2). |
| **Database not running** | Start MySQL in the XAMPP Control Panel. |
| The browser cannot open the page | Start Apache. If it does not start, another program uses port 80: in the Control Panel press Apache's **Config → httpd.conf**, change `Listen 80` to `Listen 8080`, start it, and open http://localhost:8080/rencille |
| Forgotten password | Double-click `tools\reset-password.bat` (see `USER-GUIDE.md`). |
| **Something went wrong** | The details are in `storage\logs\php-errors.log`. They are not shown in the browser on purpose. |
| `app\config.php` was lost | Double-click `tools\setup.bat`. It makes a new one and gives the two database accounts new passwords. The data stays. |

## Keeping it safe

- **Keep `app\config.php` and the backup files private.** The first holds the database passwords, the others hold all
  your business data.
- The system answers only to this computer. Do not remove `Require local` from `.htaccess`, and do not put the system
  on the internet: it is not made for that.
- Anybody who can use this computer can also open XAMPP's phpMyAdmin, because XAMPP gives its `root` account no
  password. Protect the computer with a Windows password, and do not change RENCILLE's data in phpMyAdmin.

### The XAMPP test databases

XAMPP's MariaDB has a server-wide rule that gives **every** database account full rights on databases named `test` and
`test_…`. It does not reach RENCILLE's data, but it is wider than necessary, so setup shows a `WARNING`. Setup does not
change it by itself, because other projects on this computer could depend on it. To close it, if nothing uses the `test`
database, run this once in phpMyAdmin (SQL tab):

```sql
DELETE FROM mysql.db WHERE User = '' AND Db IN ('test', 'test\\_%');
FLUSH PRIVILEGES;
```
