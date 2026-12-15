# RENCILLE Inventory: user guide

How to use the system every day, in plain language. Installing it is explained in `INSTALLATION.md`.

**Contents:** [The daily routine](#the-daily-routine) · [Logging in](#logging-in) · [Finding a part](#finding-a-part) ·
[Adding items](#adding-items) · [Stock in](#stock-in-a-delivery-arrives) · [Stock out](#stock-out-a-part-leaves) ·
[Correcting the count](#correcting-the-count) · [Low stock](#what-to-buy-low-and-out-of-stock) · [Prices](#changing-a-price) ·
[Phone models](#which-part-fits-which-phone) · [Expenses](#expenses-and-cash-outflow) · [Reports](#reports) · [Backups](#backups-the-most-important-habit) ·
[Settings](#settings) · [Forgotten password](#forgotten-password) · [Five rules](#five-rules)

## The daily routine

1. Start **MySQL** and **Apache** in the XAMPP Control Panel and open **http://localhost/rencille**.
2. When a part is sold or used in a repair: **Stock out**. When a delivery arrives: **Stock in**.
3. Look at **Alerts** to see what is running out.
4. Once a week, or when the dashboard reminds you: make a **backup** and copy it to a flash drive.

On a phone-sized window the menu is behind the **☰** button. The sun/moon button switches between dark and light.

## Logging in

- Use the username and password you chose at the first start: that account is the **administrator** and can do everything.
- Staff log in with the username and password the administrator gave them, and see only what they are allowed to
  (see **Staff accounts and permissions** below). A switched-off staff account cannot log in.
- After **5 wrong attempts in 15 minutes**, logging in is locked for 15 minutes, even with the right password.
- After 30 minutes without a click you are logged out. You can change this in **Settings → Security** (5 to 240 minutes).
- When you leave the computer, use **Log out** in the menu at the top right.

## Finding a part

**By name or code:** type in the search box at the top of any page. Several words narrow the list: `samsung a12 lcd` finds
only items that match all three. The search looks in the code, name, brand, model number, description, specifications and
compatibility notes, and in the phone models you registered for a part. Under each item you see why it was found.

**By phone model:** open **Search by Phone Model** and type the model, for example `A12` or the code on the back of the phone
(`SM-A125F`). The page lists:
- **Registered compatible parts**: parts that *you* confirmed fit this phone.
- **Mentioned but not registered**: parts whose name mentions the model but that nobody confirmed. Check the part before
  you sell it. If it fits, press **Register**.

**All Items** lists everything, with filters for category, stock status and archived items.

## Adding items

1. Press **Add Item**.
2. Type the name and choose the category and subcategory. Brand and model number are optional but help the search.
3. Type the **capital price** (what you pay for one) and the **retail price** (what the customer pays). The estimated profit
   per unit shows while you type, in red if it is a loss. `1500`, `1,500` and `1,500.50` are all fine.
4. **Opening quantity:** how many you have now.
5. Leave **Item code** empty for the next automatic code (for example `CP-00001`), or type the code you already use
   (letters, digits and hyphens). **A code is permanent.** It cannot be changed and is never used again, even after the item
   is deleted, so an old label can never mean a different part.
6. **Image (optional):** choose **Image address (URL)** and paste the address of a picture (starting with `http://` or
   `https://`), or choose **Upload a picture** and pick a JPG, PNG or WEBP file from this computer (up to 5 MB). The preview
   shows the picture before you save. To change it later, edit the item and pick another one; to remove it, choose
   **No image**. Items without a picture show a grey box icon. A picture from an address shows only while the computer is
   online; an uploaded picture always shows.
7. Press **Save item**. If a similar item exists, the form shows it. Tick **This is a different item** only if it really is one.

- **Edit** changes names and details. Prices and quantities have their own pages, so that every change is recorded.
- **Archive** hides an item you no longer sell (only when none are left). **Restore** brings it back.
- **Delete** works only for an item without history, for example one you added by mistake.
- **Categories:** add or rename categories and subcategories, or switch off **In use** to hide one.
- **All Items** shows each item's picture, capital price, retail price, profit per unit and **total capital** (on hand ×
  capital price). The item page shows the same, larger.

## The retail page for customers

**Retail Page** in the menu opens a separate page, in a new tab, that you can show to customers: the parts with their
picture, description, specifications, compatible phones, whether they are in stock and (if you allow it) the retail price.

- For customers it **never** shows capital prices, profit, total capital, item codes, quantities or history. These are
  not hidden on the screen: they are simply never sent to that page.
- It shows only items in use (not archived). For customers it has no buttons that change anything.
- **Settings → Retail page:** turn the page off, or hide the retail prices on it.
- Before you turn the screen towards a customer, close the administrator's tabs or log out, so only the retail page is
  open. Like the whole system, the retail page works only on this computer.

**Stock out from the retail page (staff mode).** While you are logged in, the retail page is in **staff mode**: a purple
bar says so, and every item also shows its code, the stock on hand and a **Stock Out** button. Customers who are not
logged in never get these.

1. Press **Stock Out** on the item.
2. Type the quantity to deduct (at most what is available), choose the reason (**Sold**, **Lost / Missing** or **Used in
   Repair**), the date and, if you like, remarks. For *Sold* and *Used in Repair* the price charged is pre-filled with the
   retail price; change it if you charged something else.
3. Press **Review stock out**, check the figures, then **Confirm stock out**. You come back to the retail page with the new
   quantity.

It is the same stock out as in the main inventory: there is only one stock quantity, so the item page, Movement History,
the reports and the low-stock alerts show the new figure at once. *Lost / Missing* is recorded as "Lost": it is not a sale
and is not counted in the parts profit. The retail page never shows capital prices or profit, not even in staff mode.

**Customer view** (in the purple bar) hides the staff figures and buttons while you stay logged in; a small **Staff mode**
link at the bottom of the page brings them back. Logging out is still the safest before a customer uses the screen.

## Stock in: a delivery arrives

1. Open the item and press **Stock in** (or open **Stock In** in the menu and search for the item).
2. Type the quantity and what **one unit of this delivery** cost you.
3. Check **Before and after**, then press **Record stock in**.

If the cost differs from before, the capital price becomes the average of the old and the new stock.
Example: 3 pcs at ₱1,200 and 5 new pcs at ₱1,250 give 8 pcs at ₱1,231.25. Your retail price never changes by itself. The page
warns you when the new cost is above it.

Enter a delivery **before** the sales that follow it: the average follows the order in which you save, not the dates.

## Stock out: a part leaves

1. Open the item and press **Stock out**.
2. Type the quantity and choose the reason: **sold**, **used in repair**, defective, returned to supplier, lost or other.
3. For *sold* and *used in repair*, type the price you really charged **for the part**, without your labor. You can put the job
   order number in **Reference**.
4. Press **Review stock out**, check the figures, then **Confirm stock out**.

The system never lets the stock go below zero. If you click twice by accident, it is recorded only once. You can also
stock out straight from the retail page (see [The retail page for customers](#the-retail-page-for-customers)).

## Correcting the count

When the shelf and the system differ, press **Adjust** on the item. Type the number you **counted** (not the difference), the
reason and a short note, then confirm. Movements cannot be edited or deleted. Correct a mistake the same way: with
**Adjust**. **Movement History** shows every change: when, how many, why, and the quantity before and after.

## What to buy: low and out of stock

**Alerts** lists items that are out of stock or low, each with a **Stock in** button. An item is low when its quantity is at
or below its own low-stock level, or the general level in **Settings → Inventory defaults** if it has none.
For a list to take to the supplier, print **Reports → Reorder List**. It has an empty column for the quantity to order.

## Changing a price

Open the item and press **Change price**. Type the new capital or retail price and, if you like, a note. Check **Before and
after**, then press **Save new prices**. A price below the capital price is allowed (clearance), but the page warns you.
**Price History** keeps every change with the old and the new price.

## Which part fits which phone

The system **never decides by itself** that a part fits a phone. Every link is one you confirmed.

1. **Brands & Models:** add the brand (Samsung), then its models (Galaxy A12). In **Other names / model codes** type the codes
   printed on the phone, separated by commas: `SM-A125F, A125`.
2. Open the part. Under **Compatible phone models**, type part of the model's name, tick the models it fits, add a note if
   needed (`Incell only`), and press **Link ticked models**.

The speech-bubble button changes a note. The **X** removes a link and keeps the part and the model. Phone models are for
cellphone parts; computer, CCTV and Piso WiFi items have **Specifications** and **Compatibility notes** instead.

## Expenses and cash outflow

Record here every amount you take out of the business: rent, electricity, internet, water, wages, transportation, office
supplies, repairs of the shop, and also what you take for yourself. Open **Expenses** in the menu.

**Add an expense:** **Expenses → Add Expense**. Type a title (for example "Store rent for December"), choose the category,
the amount in pesos, the date and how it was paid (**Cash**, **GCash**, **Bank Transfer** or **Other**). Remarks and a
picture of the receipt (a photo, or a screenshot of a GCash or bank confirmation: JPG, PNG or WEBP, up to 5 MB) are
optional. Press **Save expense** once; a double click does not record it twice.

**Business expenses and your own withdrawals are kept apart.** Every category is one of two kinds:

- **Business operating expense:** the costs of running the shop (the first nine categories).
- **Owner's personal withdrawal:** money you take out for yourself. It is **never** added to the business expenses. The
  pages show it on its own, and "total cash outflow" is the two together.

The kind is chosen when a category is made and never changes. **Expense Categories** lets you add your own (choose the kind
carefully), rename one, or switch one off so it no longer appears on the form. A category can be deleted only while no
expense uses it.

**Overview:** business expenses today, this month and this year, your withdrawals next to them, the totals by period, the
biggest categories and the latest expenses. If you set a **monthly budget** (**Settings → Expense budget**), it also shows
how much of the budget is left; without a budget, nothing is shown.

**Expense History:** every expense, newest first. Choose **Today**, **This week**, **This month**, **This year** or your own
dates, a category, a kind or a payment method, or search by words. The totals above the list follow the filters. Open an
expense to see everything about it, its receipt and its change history. **Print** makes a clean list.

**Mistakes:** **Edit** an expense to correct it; what you changed is kept in its change history. To cancel a wrong record,
press **Void** and type the reason. A voided expense is **not deleted**: it stays in the history, marked *Voided*, with the
reason, and it is no longer counted in any total.

> **These are the expenses you recorded, not the money in the drawer.** The system does not keep a cash balance, so it does
> not subtract expenses from your sales. Expenses never change the stock, the capital prices or the parts profit.

## Reports

| Report | Answers |
|---|---|
| Inventory Valuation | What is my stock worth, per category? |
| Stock Status | How many of each item do I have? |
| Reorder List | What should I buy? |
| Stock Movements | What came in and went out in this period? |
| Price Changes | Which prices changed? |
| Recorded Parts Profit | What did I earn on parts? **Labor and expenses are not included.** |
| Phone Compatibility | Which parts are registered for each phone model, and which parts have no model yet? |
| Expenses & Cash Outflow | How much did the shop spend, on what, month by month? My own withdrawals are shown separately. |

Choose the filters and press **Apply**. **Print** makes a clean page with the shop's name, the filters and the date. In the
print window you can choose **Save as PDF** instead of a printer. A report lists at most 5,000 rows and says so when there
are more, but its totals always count everything.

## Backups: the most important habit

A backup is one file with everything: items, stock, prices, expenses, history and settings. Pictures (of items and of
receipts) are files of their own: see `INSTALLATION.md` when you move to another computer.

**Make one** at least once a week: **Backup & Restore → Create backup now → Download it**.

> **Copy the file off this computer**, to a flash drive or another computer. If this computer breaks or is stolen, a
> backup that is only on it is lost too.

Without logging in, you can double-click `tools\backup.bat`; the file is then in `storage\backups`.

**Restore** brings back an old state. It replaces **all** current data:

1. On **Backup & Restore**, press **Restore** next to a backup, or choose a file under **Restore from a file**.
2. Compare what is in the file with what is in the system now.
3. Type `RESTORE` and press the red button. Do not turn off the computer. A large shop takes about 10 seconds.
4. Log in with the username and password **from the time of the backup**.

- The current data is saved first as a **safety backup**. If you restored the wrong file, restore that one.
- If the power fails during a restore, start MySQL and Apache and open any page. The system puts the data from before back.
- Item codes used since the backup stay reserved.

> **Restore only backups that you made yourself with this system.** The system can see whether a file is damaged, but it
> cannot know who made it. Never restore a file that somebody sent you. A backup holds all your business data: keep it
> private.

## Settings

- **Business:** the shop's name, address and phone number for printed reports.
- **Inventory defaults:** the general low-stock level.
- **Security:** minutes until the automatic logout.
- **Backup reminder:** after how many days the dashboard reminds you.
- **Retail page:** turn the customers' page on or off, and choose whether it shows retail prices.
- **Expense budget:** a monthly budget for business operating expenses (your withdrawals are not counted). 0 means no budget.
- **Check data:** compares every quantity, price and item code with its own history. It normally says **Everything
  matches**. If it doesn't, the data was changed outside the system: make a backup, and ask the person who looks after the
  system before you go on.
- **My account** and **Password:** your name, username and password. A new password ends every other open login.
  Staff see their own details here (only the administrator changes them) and can change their own password.
- Staff with **View Settings** see these settings without a Save button; only the administrator changes them.

## Staff accounts and permissions

The administrator opens **Staff Accounts** in the menu (System). Staff never see the administrator account there.

- **Add staff account:** full name, username (unique, 3 to 50 letters, digits, dots, hyphens or underscores), password
  typed twice (at least 8 characters), status (Active or Inactive) and the permissions. A new account has **no permission**
  until you tick some. Tell the person the password yourself.
- **Permissions:** the button of each account opens its permissions, in 9 groups (Dashboard, Inventory, Stock, Retail Page,
  Phone Compatibility, Prices, Reports, Expenses, System). Every permission has its name and a sentence that says exactly
  what it allows. **Select all** / **Deselect all** work per group; nothing changes until **Save permissions**. Changes
  apply at the staff member's next click.
- **Money:** capital prices, retail prices and profit are separate permissions (View Capital Cost, View Retail Price, View
  Profit Information). Without them, those figures are left out of every page, report and printout for that person.
- **Edit:** name, username and Active / Inactive. Switching an account off ends its open login at the next click.
- **Change password:** type the new password twice. The old one is never shown or needed. Every open login of that
  account ends. There is no e-mail recovery: staff who forget their password ask you for a new one.
- **Activity:** logins, changes to the account, refused requests (someone tried a page they may not open) and the stock
  movements, price changes and expenses the account recorded.
- **Manage Staff Accounts** (a permission you can give a trusted staff member) lets them add staff accounts and change the
  details, password and status of other staff accounts that have no permission they lack. It never lets them see or change
  the administrator account, their own account on these pages, or anyone's permissions: only you give permissions.
- Only you can: give permissions, change the administrator account, download, upload or delete backups, save settings,
  change categories and change capital prices. A staff member who restores a backup (Restore Database) can use only the
  backups on this computer, and every account, password and permission stays as it is.

## Forgotten password

1. Start **MySQL** in the XAMPP Control Panel.
2. Double-click **`C:\xampp\htdocs\rencille\tools\reset-password.bat`** and type `YES`.
3. It shows a temporary password. Log in with it. You must then choose a new password.

This is for the administrator's password. A staff member who forgot their password asks the administrator, who sets a new
one in **Staff Accounts → Change password**.

## Five rules

1. **Copy backups off this computer.**
2. **Restore only your own backups.**
3. **Never change RENCILLE's data in phpMyAdmin.** The history would no longer match.
4. **Enter stock movements on the same day**, deliveries before sales.
5. **Register a phone model for a part only when you are sure it fits.**
