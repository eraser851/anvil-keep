<?php

/*
 * The Moreno household of the approved Keep 0.1 mockups (mockups/keep-0.1,
 * tools/data.cjs), transcribed: its accounts, with their balances at the end
 * of September 30 and today (October 24, 2026) in cents, and its October 2026
 * rows. Every name is invented except the store names, which are written the
 * way bank statements print them.
 *
 * "source" says how each row reaches Keep in the fixture: csv-sep and csv-oct
 * are the two Northfield CSV files, qfx-oct the Lakeshore QFX file, mc-oct the
 * Pinecrest CSV file, manual is typed by hand. A transfer's other side is
 * either added by Keep ("marked") or comes from the QFX file.
 */

return [
    'accounts' => [
        ['key' => 'chk', 'name' => 'Everyday Checking', 'kind' => 'checking', 'institution' => 'Northfield Credit Union', 'last_four' => '4417', 'sep30' => 304632, 'today' => 421836],
        ['key' => 'sav', 'name' => 'Joint Savings', 'kind' => 'savings', 'institution' => 'Northfield Credit Union', 'last_four' => '9032', 'sep30' => 1225000, 'today' => 1265000],
        ['key' => 'emg', 'name' => 'Emergency Fund', 'kind' => 'savings', 'institution' => 'Lakeshore Bank', 'last_four' => '1186', 'sep30' => 799408, 'today' => 800512],
        ['key' => 'visa', 'name' => 'Travel Rewards Visa', 'kind' => 'credit', 'institution' => 'Lakeshore Bank', 'last_four' => '7741', 'sep30' => -57491, 'today' => -128457],
        ['key' => 'mc', 'name' => 'Everyday Cash Mastercard', 'kind' => 'credit', 'institution' => 'Pinecrest Card Services', 'last_four' => '2290', 'sep30' => -25176, 'today' => -31840],
        ['key' => 'cash', 'name' => 'Wallet cash', 'kind' => 'cash', 'institution' => null, 'last_four' => null, 'sep30' => 6600, 'today' => 14200],
        ['key' => 'car', 'name' => 'Car loan', 'kind' => 'loan', 'institution' => 'Northfield Credit Union', 'last_four' => '5508', 'sep30' => -1526166, 'today' => -1487219],
        ['key' => 'hsa', 'name' => 'Health savings (HSA)', 'kind' => 'other', 'institution' => 'Summit Health Bank', 'last_four' => '6610', 'sep30' => 341288, 'today' => 341288],
    ],
    'archived' => [
        ['key' => 'old', 'name' => 'College checking', 'kind' => 'checking', 'institution' => 'Old Mill Bank', 'last_four' => '0375', 'archived' => '2026-03-02'],
        ['key' => 'fuelcard', 'name' => 'Fuel Rewards card', 'kind' => 'credit', 'institution' => 'Pinecrest Card Services', 'last_four' => '8812', 'archived' => '2026-06-30'],
    ],
    'rows' => [
        ['account' => 'chk', 'date' => '2026-10-01', 'bank' => 'BRIGHTLINE LOGISTICS PAYROLL PPD', 'amount' => 318422, 'payee' => 'Brightline Logistics', 'category' => 'Income › Paycheck', 'memo' => 'Direct deposit', 'source' => 'csv-sep'],
        ['account' => 'chk', 'date' => '2026-10-01', 'bank' => 'MAPLE COURT APTS WEB PMT', 'amount' => -185000, 'payee' => 'Maple Court Apartments', 'category' => 'Home › Rent or mortgage', 'memo' => 'October rent', 'source' => 'csv-sep'],
        ['account' => 'chk', 'date' => '2026-10-02', 'bank' => 'TRADER JOE S #552 OAKLAND CA', 'amount' => -8643, 'payee' => 'TRADER JOE S #552 OAKLAND CA', 'category' => 'Food › Groceries', 'memo' => null, 'source' => 'csv-sep'],
        ['account' => 'visa', 'date' => '2026-10-02', 'bank' => 'DELTA AIR 0062312345678', 'amount' => -41260, 'payee' => 'DELTA AIR 0062312345678', 'category' => 'Fun › Travel', 'memo' => 'San Diego, Nov 14', 'source' => 'qfx-oct'],
        ['account' => 'chk', 'date' => '2026-10-03', 'bank' => 'SHELL OIL 57442 OAKLAND CA', 'amount' => -4810, 'payee' => 'SHELL OIL 57442 OAKLAND CA', 'category' => 'Transportation › Fuel', 'memo' => null, 'source' => 'csv-oct'],
        ['account' => 'chk', 'date' => '2026-10-03', 'bank' => 'STARBUCKS STORE 08812 OAKLAND CA', 'amount' => -645, 'payee' => 'STARBUCKS STORE 08812 OAKLAND CA', 'category' => 'Food › Dining out', 'memo' => null, 'source' => 'csv-oct'],
        ['account' => 'mc', 'date' => '2026-10-03', 'bank' => 'SPROUTS FARMERS MKT #412 OAKLAND CA', 'amount' => -2210, 'payee' => 'SPROUTS FARMERS MKT #412 OAKLAND CA', 'category' => 'Food › Groceries', 'memo' => null, 'source' => 'mc-oct'],
        ['account' => 'chk', 'date' => '2026-10-04', 'bank' => 'SAFEWAY #1711 OAKLAND CA', 'amount' => -6218, 'payee' => 'SAFEWAY #1711 OAKLAND CA', 'category' => 'Food › Groceries', 'memo' => null, 'source' => 'csv-oct'],
        ['account' => 'visa', 'date' => '2026-10-04', 'bank' => 'AMAZON MKTPL*2B7Q43KL0', 'amount' => -2748, 'payee' => 'AMAZON MKTPL*2B7Q43KL0', 'category' => 'Shopping › Household', 'memo' => null, 'source' => 'qfx-oct'],
        ['account' => 'chk', 'date' => '2026-10-05', 'bank' => 'NETFLIX.COM LOS GATOS CA', 'amount' => -1549, 'payee' => 'NETFLIX.COM LOS GATOS CA', 'category' => 'Fun › Subscriptions', 'memo' => null, 'source' => 'csv-oct'],
        ['account' => 'chk', 'date' => '2026-10-05', 'bank' => 'CHIPOTLE 2291 OAKLAND CA', 'amount' => -2385, 'payee' => 'CHIPOTLE 2291 OAKLAND CA', 'category' => 'Food › Dining out', 'memo' => null, 'source' => 'csv-oct'],
        ['account' => 'chk', 'date' => '2026-10-06', 'bank' => 'PG&E WEB ONLINE PMT', 'amount' => -11207, 'payee' => 'PG&E WEB ONLINE PMT', 'category' => 'Bills › Utilities', 'memo' => null, 'source' => 'csv-oct'],
        ['account' => 'chk', 'date' => '2026-10-06', 'bank' => 'WALGREENS #3321 OAKLAND CA', 'amount' => -1299, 'payee' => 'WALGREENS #3321 OAKLAND CA', 'category' => 'Health › Pharmacy', 'memo' => null, 'source' => 'csv-oct'],
        ['account' => 'visa', 'date' => '2026-10-06', 'bank' => 'UBER *TRIP HELP.UBER.COM', 'amount' => -1842, 'payee' => 'UBER *TRIP HELP.UBER.COM', 'category' => 'Transportation › Rideshare', 'memo' => null, 'source' => 'qfx-oct'],
        ['account' => 'chk', 'date' => '2026-10-07', 'bank' => 'TRADER JOE S #552 OAKLAND CA', 'amount' => -7106, 'payee' => 'TRADER JOE S #552 OAKLAND CA', 'category' => 'Food › Groceries', 'memo' => null, 'source' => 'csv-oct'],
        ['account' => 'mc', 'date' => '2026-10-07', 'bank' => 'LYFT *RIDE TUE 8AM', 'amount' => -1430, 'payee' => 'LYFT *RIDE TUE 8AM', 'category' => 'Transportation › Rideshare', 'memo' => null, 'source' => 'mc-oct'],
        ['account' => 'chk', 'date' => '2026-10-08', 'bank' => 'EBMUD WATER BILL PMT', 'amount' => -6431, 'payee' => 'EBMUD WATER BILL PMT', 'category' => 'Bills › Utilities', 'memo' => null, 'source' => 'csv-oct'],
        ['account' => 'chk', 'date' => '2026-10-08', 'bank' => 'SPOTIFY USA 877-778-1161 NY', 'amount' => -1199, 'payee' => 'SPOTIFY USA 877-778-1161 NY', 'category' => 'Fun › Subscriptions', 'memo' => null, 'source' => 'csv-oct'],
        ['account' => 'visa', 'date' => '2026-10-08', 'bank' => 'APPLE.COM/BILL 866-712-7753', 'amount' => -299, 'payee' => 'APPLE.COM/BILL 866-712-7753', 'category' => 'Fun › Subscriptions', 'memo' => 'iCloud storage', 'source' => 'qfx-oct'],
        ['account' => 'chk', 'date' => '2026-10-09', 'bank' => 'COMCAST XFINITY 800-266-2278 CA', 'amount' => -8000, 'payee' => 'COMCAST XFINITY 800-266-2278 CA', 'category' => 'Bills › Internet', 'memo' => null, 'source' => 'csv-oct'],
        ['account' => 'chk', 'date' => '2026-10-09', 'bank' => 'PEETS COFFEE 0412 OAKLAND CA', 'amount' => -525, 'payee' => 'PEETS COFFEE 0412 OAKLAND CA', 'category' => 'Food › Dining out', 'memo' => null, 'source' => 'csv-oct'],
        ['account' => 'visa', 'date' => '2026-10-09', 'bank' => 'SPROUTS FARMERS MKT #412', 'amount' => -4412, 'payee' => 'SPROUTS FARMERS MKT #412', 'category' => 'Food › Groceries', 'memo' => null, 'source' => 'qfx-oct'],
        ['account' => 'chk', 'date' => '2026-10-10', 'bank' => 'TARGET 00012345 OAKLAND CA', 'amount' => -5792, 'payee' => 'TARGET 00012345 OAKLAND CA', 'category' => 'Shopping › Household', 'memo' => null, 'source' => 'csv-oct'],
        ['account' => 'chk', 'date' => '2026-10-10', 'bank' => 'STATE FARM INSURANCE AUTO PMT', 'amount' => -14820, 'payee' => 'STATE FARM INSURANCE AUTO PMT', 'category' => 'Bills › Insurance', 'memo' => null, 'source' => 'csv-oct'],
        ['account' => 'chk', 'date' => '2026-10-11', 'bank' => 'WHOLE FOODS MARKET #10235 OAKLAND CA', 'amount' => -7466, 'payee' => 'WHOLE FOODS MARKET #10235 OAKLAND CA', 'category' => 'Food › Groceries', 'memo' => null, 'source' => 'csv-oct'],
        ['account' => 'chk', 'date' => '2026-10-11', 'bank' => 'LYFT *RIDE SUN 4PM 855-865-9553 CA', 'amount' => -1680, 'payee' => 'LYFT *RIDE SUN 4PM 855-865-9553 CA', 'category' => 'Transportation › Rideshare', 'memo' => null, 'source' => 'csv-oct'],
        ['account' => 'visa', 'date' => '2026-10-11', 'bank' => 'REI #61 BERKELEY', 'amount' => -8995, 'payee' => 'REI #61 BERKELEY', 'category' => 'Shopping › Clothing', 'memo' => 'Rain jackets', 'source' => 'qfx-oct'],
        ['account' => 'chk', 'date' => '2026-10-12', 'bank' => 'OAKLAND ZOO TICKETS OAKLAND CA', 'amount' => -5400, 'payee' => 'OAKLAND ZOO TICKETS OAKLAND CA', 'category' => 'Fun › Entertainment', 'memo' => null, 'source' => 'csv-oct'],
        ['account' => 'chk', 'date' => '2026-10-12', 'bank' => 'SHELL OIL 57442 OAKLAND CA', 'amount' => -5137, 'payee' => 'SHELL OIL 57442 OAKLAND CA', 'category' => 'Transportation › Fuel', 'memo' => null, 'source' => 'csv-oct'],
        ['account' => 'mc', 'date' => '2026-10-12', 'bank' => 'WALGREENS #3321', 'amount' => -849, 'payee' => 'WALGREENS #3321', 'category' => 'Health › Pharmacy', 'memo' => null, 'source' => 'mc-oct'],
        ['account' => 'chk', 'date' => '2026-10-13', 'bank' => 'CVS/PHARMACY #08832 OAKLAND CA', 'amount' => -3119, 'payee' => 'CVS/PHARMACY #08832 OAKLAND CA', 'category' => 'Health › Pharmacy', 'memo' => null, 'source' => 'csv-oct'],
        ['account' => 'chk', 'date' => '2026-10-13', 'bank' => 'CLIPPER AUTOLOAD SAN FRANCISCO CA', 'amount' => -4000, 'payee' => 'CLIPPER AUTOLOAD SAN FRANCISCO CA', 'category' => 'Transportation › Transit', 'memo' => null, 'source' => 'csv-oct'],
        ['account' => 'visa', 'date' => '2026-10-13', 'bank' => 'STARBUCKS STORE 05532', 'amount' => -585, 'payee' => 'STARBUCKS STORE 05532', 'category' => 'Food › Dining out', 'memo' => null, 'source' => 'qfx-oct'],
        ['account' => 'visa', 'date' => '2026-10-14', 'bank' => 'MARRIOTT SAN DIEGO MARQUIS', 'amount' => -31800, 'payee' => 'MARRIOTT SAN DIEGO MARQUIS', 'category' => 'Fun › Travel', 'memo' => 'Deposit, Nov 14 to 16', 'source' => 'qfx-oct'],
        ['account' => 'chk', 'date' => '2026-10-15', 'bank' => 'BRIGHTLINE LOGISTICS PAYROLL PPD', 'amount' => 318422, 'payee' => 'Brightline Logistics', 'category' => 'Income › Paycheck', 'memo' => 'Direct deposit', 'source' => 'csv-oct'],
        ['account' => 'chk', 'date' => '2026-10-15', 'bank' => 'VERIZON WIRELESS PAYMENTS', 'amount' => -9500, 'payee' => 'VERIZON WIRELESS PAYMENTS', 'category' => 'Bills › Phone', 'memo' => null, 'source' => 'csv-oct'],
        ['account' => 'chk', 'date' => '2026-10-15', 'bank' => 'TRADER JOE S #552 OAKLAND CA', 'amount' => -5840, 'payee' => 'TRADER JOE S #552 OAKLAND CA', 'category' => 'Food › Groceries', 'memo' => null, 'source' => 'csv-oct'],
        ['account' => 'emg', 'date' => '2026-10-15', 'bank' => 'INTEREST PAID', 'amount' => 1104, 'payee' => 'INTEREST PAID', 'category' => 'Income › Interest', 'memo' => null, 'source' => 'qfx-oct'],
        ['account' => 'chk', 'date' => '2026-10-16', 'bank' => 'THE HOME DEPOT #0628 EMERYVILLE CA', 'amount' => -8412, 'payee' => 'THE HOME DEPOT #0628 EMERYVILLE CA', 'category' => 'Home › Home improvement', 'memo' => null, 'source' => 'csv-oct'],
        ['account' => 'chk', 'date' => '2026-10-16', 'bank' => 'CHEVRON 0207713 OAKLAND CA', 'amount' => -4688, 'payee' => 'CHEVRON 0207713 OAKLAND CA', 'category' => 'Transportation › Fuel', 'memo' => null, 'source' => 'csv-oct'],
        ['account' => 'visa', 'date' => '2026-10-16', 'bank' => 'DOORDASH*THAI BASIL', 'amount' => -3270, 'payee' => 'DOORDASH*THAI BASIL', 'category' => 'Food › Dining out', 'memo' => null, 'source' => 'qfx-oct'],
        ['account' => 'chk', 'date' => '2026-10-17', 'bank' => 'VENMO CASHOUT PPD ID 5264681992', 'amount' => 4500, 'payee' => 'VENMO CASHOUT PPD ID 5264681992', 'category' => null, 'memo' => null, 'source' => 'csv-oct'],
        ['account' => 'chk', 'date' => '2026-10-17', 'bank' => 'IN N OUT BURGER #312 OAKLAND CA', 'amount' => -2140, 'payee' => 'IN N OUT BURGER #312 OAKLAND CA', 'category' => 'Food › Dining out', 'memo' => null, 'source' => 'csv-oct'],
        ['account' => 'mc', 'date' => '2026-10-17', 'bank' => 'PANERA BREAD #204512', 'amount' => -1625, 'payee' => 'PANERA BREAD #204512', 'category' => 'Food › Dining out', 'memo' => null, 'source' => 'mc-oct'],
        ['account' => 'chk', 'date' => '2026-10-18', 'bank' => 'COSTCO WHSE #0123 SAN LEANDRO CA', 'amount' => -21358, 'payee' => 'Costco', 'category' => 'Food › Groceries', 'memo' => 'Groceries and a new kettle', 'source' => 'csv-oct'],
        ['account' => 'chk', 'date' => '2026-10-18', 'bank' => 'RIVERSIDE UNIFIED SCHOOL DISTRICT LUNCH ACCOUNT ONLINE PAYMENT', 'amount' => -4000, 'payee' => 'RIVERSIDE UNIFIED SCHOOL DISTRICT LUNCH ACCOUNT ONLINE PAYMENT', 'category' => 'Kids › School', 'memo' => null, 'source' => 'csv-oct'],
        ['account' => 'visa', 'date' => '2026-10-18', 'bank' => 'THE HOME DEPOT #0628', 'amount' => -12633, 'payee' => 'THE HOME DEPOT #0628', 'category' => 'Home › Home improvement', 'memo' => 'Paint and rollers', 'source' => 'qfx-oct'],
        ['account' => 'chk', 'date' => '2026-10-19', 'bank' => null, 'amount' => -12000, 'payee' => 'Riverside Piano Studio', 'category' => 'Kids › Lessons', 'memo' => 'Check 1043, October lessons', 'source' => 'manual'],
        ['account' => 'chk', 'date' => '2026-10-19', 'bank' => 'SAFEWAY #1711 OAKLAND CA', 'amount' => -3877, 'payee' => 'SAFEWAY #1711 OAKLAND CA', 'category' => 'Food › Groceries', 'memo' => null, 'source' => 'csv-oct'],
        ['account' => 'visa', 'date' => '2026-10-19', 'bank' => 'OLD NAVY ON-LINE', 'amount' => -4600, 'payee' => 'OLD NAVY ON-LINE', 'category' => 'Shopping › Clothing', 'memo' => null, 'source' => 'qfx-oct'],
        ['account' => 'chk', 'date' => '2026-10-20', 'bank' => 'STARBUCKS STORE 08812 OAKLAND CA', 'amount' => -715, 'payee' => 'STARBUCKS STORE 08812 OAKLAND CA', 'category' => 'Food › Dining out', 'memo' => null, 'source' => 'csv-oct'],
        ['account' => 'chk', 'date' => '2026-10-21', 'bank' => 'SQ *BLUE BOTTLE COFFEE OAKLAND CA 94612 0423', 'amount' => -675, 'payee' => 'SQ *BLUE BOTTLE COFFEE OAKLAND CA 94612 0423', 'category' => null, 'memo' => null, 'source' => 'csv-oct'],
        ['account' => 'chk', 'date' => '2026-10-21', 'bank' => 'KAISER PERMANENTE COPAY OAKLAND CA', 'amount' => -3000, 'payee' => 'KAISER PERMANENTE COPAY OAKLAND CA', 'category' => 'Health › Doctor', 'memo' => null, 'source' => 'csv-oct'],
        ['account' => 'chk', 'date' => '2026-10-22', 'bank' => 'AMAZON.COM*2K4L91AB3 AMZN.COM/BILL WA', 'amount' => -3899, 'payee' => 'AMAZON.COM*2K4L91AB3 AMZN.COM/BILL WA', 'category' => 'Shopping › Household', 'memo' => null, 'source' => 'csv-oct'],
        ['account' => 'chk', 'date' => '2026-10-22', 'bank' => 'PAYPAL *INSTXFER MARKETPLACE SELLER 402-935-7733 CA', 'amount' => -6400, 'payee' => 'PAYPAL *INSTXFER MARKETPLACE SELLER 402-935-7733 CA', 'category' => null, 'memo' => null, 'source' => 'csv-oct'],
        ['account' => 'visa', 'date' => '2026-10-22', 'bank' => 'TRADER JOE S #552', 'amount' => -3318, 'payee' => 'TRADER JOE S #552', 'category' => 'Food › Groceries', 'memo' => null, 'source' => 'qfx-oct'],
        ['account' => 'chk', 'date' => '2026-10-23', 'bank' => 'TARGET 00012345 OAKLAND CA RETURN', 'amount' => 1899, 'payee' => 'TARGET 00012345 OAKLAND CA RETURN', 'category' => 'Shopping › Household', 'memo' => 'Returned the lamp', 'source' => 'csv-oct'],
        ['account' => 'chk', 'date' => '2026-10-23', 'bank' => 'WHOLE FOODS MARKET #10235 OAKLAND CA', 'amount' => -4932, 'payee' => 'WHOLE FOODS MARKET #10235 OAKLAND CA', 'category' => 'Food › Groceries', 'memo' => null, 'source' => 'csv-oct'],
        ['account' => 'chk', 'date' => '2026-10-23', 'bank' => 'AMC BAY STREET 16 EMERYVILLE CA', 'amount' => -3225, 'payee' => 'AMC BAY STREET 16 EMERYVILLE CA', 'category' => 'Fun › Entertainment', 'memo' => null, 'source' => 'csv-oct'],
        ['account' => 'visa', 'date' => '2026-10-23', 'bank' => 'CHEVRON 0207713', 'amount' => -5204, 'payee' => 'CHEVRON 0207713', 'category' => 'Transportation › Fuel', 'memo' => null, 'source' => 'qfx-oct'],
        ['account' => 'mc', 'date' => '2026-10-23', 'bank' => 'SQ *SIGHTGLASS COFFEE SAN FRANCISCO CA', 'amount' => -550, 'payee' => 'SQ *SIGHTGLASS COFFEE SAN FRANCISCO CA', 'category' => null, 'memo' => null, 'source' => 'mc-oct'],
        ['account' => 'cash', 'date' => '2026-10-24', 'bank' => null, 'amount' => -2400, 'payee' => 'Grand Lake Farmers Market', 'category' => 'Food › Groceries', 'memo' => 'Apples and bread', 'source' => 'manual'],
    ],
    'transfers' => [
        ['from' => 'chk', 'to' => 'sav', 'date' => '2026-10-04', 'to_date' => '2026-10-04', 'amount' => 40000, 'from_bank' => 'NORTHFIELD ONLINE TRANSFER TO SAV 9032', 'to_payee' => 'Transfer from Everyday Checking', 'to_source' => 'marked'],
        ['from' => 'chk', 'to' => 'car', 'date' => '2026-10-14', 'to_date' => '2026-10-14', 'amount' => 38947, 'from_bank' => 'NORTHFIELD LOAN PMT 5508', 'to_payee' => 'Payment from Everyday Checking', 'to_source' => 'marked'],
        ['from' => 'chk', 'to' => 'visa', 'date' => '2026-10-20', 'to_date' => '2026-10-21', 'amount' => 50000, 'from_bank' => 'LAKESHORE BANK CC PAYMENT ONLINE PMT', 'to_payee' => 'PAYMENT THANK YOU', 'to_source' => 'qfx-oct'],
        ['from' => 'chk', 'to' => 'cash', 'date' => '2026-10-22', 'to_date' => '2026-10-22', 'amount' => 10000, 'from_bank' => 'ATM WITHDRAWAL NORTHFIELD CU 1450 BROADWAY OAKLAND', 'to_payee' => 'Cash from the ATM', 'to_source' => 'marked'],
    ],
];
