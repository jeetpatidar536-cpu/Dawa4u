# dawa4u core (WordPress plugin)

Runs dawa4u on WooCommerce:

- **Medicines** — the 40 medicines are added as WooCommerce products on first run (dawa4u.in/medicines/). Medicines marked "Needs prescription" ask for a photo of the prescription at checkout.
- **Prescriptions** — checked by the partner pharmacy's pharmacist before packing. Customers can also send a prescription first (Upload prescription); the pharmacist adds the medicines and the customer gets an email to pay.
- **dawaPass** — ₹100 for 30 days: 15% off medicines, free delivery.
- **Charges** — delivery ₹25 (free with dawaPass) + handling ₹5. Change them in WooCommerce → dawa4u partners.
- **Pharmacy dashboard** (/pharmacy-dashboard/) — its own full-screen app: overview with today's numbers, prescriptions to check, orders to pack, prescription requests, orders with the rider, history, the medicine list and shop details, with a chime when a new order arrives.
- **Rider dashboard** (/rider-dashboard/) — sign up with email verification; the dawa4u team approves them in WooCommerce → dawa4u partners.
- **Prescription prices from nearby pharmacies** — a prescription goes to up to 5 open pharmacies near the customer. Each reads it and sends its price (never above MRP) or says it can't fill it. The customer sees every price with delivery, best price on top, chooses one and pays; that pharmacy packs and ships. “None of these” at the bottom cancels. Normal catalogue orders keep their fixed price.
- **AI stock converter** — the pharmacy uploads its Marg / billing-software stock file and does nothing else. Sure matches link at once; every other line with stock is read by AI (Google Gemini or Anthropic Claude, key in WooCommerce → dawa4u partners → AI stock converter) in the background: brand → generic name, strength, form. Same salt + strength + form (+ SR/combination checks done in code) → linked to the dawa4u medicine; otherwise added as a new dawa4u medicine at the file's MRP (prescription required unless clearly OTC). AI readings are cached for every pharmacy, so the same names never cost a second call.
- **Item codes** — every pharmacy's billing software has its own codes and names. dawa4u keeps each stock file's raw lines, links each item to one dawa4u medicine (sure matches at once; brand/fuzzy matches suggested and confirmed once by a pharmacist, never used before that), remembers the links, and gives the pharmacy its products in dawa4u style (screen + CSV). Orders show the pharmacy's own item code (CSV column and `your_code` in the API); the stock API accepts `your_code`.
- **Mobile number + OTP log-in** (customers, website) — on My account, Upload prescription and checkout the customer types their mobile number and the 6-digit SMS code. A new number gets a new customer account; existing email customers can add their number on the My account dashboard. Pharmacies, riders and staff keep email + password. Turn it on in WooCommerce → dawa4u partners → Mobile OTP log-in (Fast2SMS Quick SMS needs no DLT; MSG91 or 2Factor need a DLT template; "Website only" by default, so the phone apps keep their usual log-in). Codes last 5 minutes, 5 tries; limits per number, per IP and per day.
- **Delivery code** — the customer tells the rider a 4-digit code; the rider enters it to finish the delivery.

Order statuses: Prescription request → Prescription check → Processing (packing) → Ready for pickup → Out for delivery → Completed.

Prescription files are stored in `wp-content/uploads/dawa4u-rx/` (closed to the web); only the customer, their pharmacy and the dawa4u team can open them.
