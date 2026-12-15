<!DOCTYPE html>
<html lang="hy" xmlns="http://www.w3.org/1999/xhtml">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="x-apple-disable-message-reformatting">
    <meta name="color-scheme" content="light">
    <meta name="supported-color-schemes" content="light">
    <title>{{ $brand }} — Էլ. փոստի հաստատում</title>
</head>
<body style="margin:0; padding:0; background-color:#f3f5f9; -webkit-text-size-adjust:100%; -ms-text-size-adjust:100%;">
    {{-- Preview line shown next to the subject in the inbox list --}}
    <div style="display:none; max-height:0; overflow:hidden; mso-hide:all; font-size:1px; line-height:1px; color:#f3f5f9; opacity:0;">
        Ձեր հաստատման կոդը՝ {{ $code }}։ Կոդը գործում է {{ $minutes }} րոպե։
    </div>

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#f3f5f9;">
        <tr>
            <td align="center" style="padding:32px 16px;">

                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:560px;">

                    {{-- Brand --}}
                    <tr>
                        <td align="left" style="padding:0 4px 20px 4px; font-family:Arial, Helvetica, sans-serif; font-size:26px; font-weight:bold; letter-spacing:-0.5px; color:#14306b;">
                            {{ $brand }}
                        </td>
                    </tr>

                    {{-- Card --}}
                    <tr>
                        <td style="background-color:#ffffff; border-radius:12px; border:1px solid #e3e8f0; border-top:4px solid #1d4ed8;">
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                                <tr>
                                    <td style="padding:36px 36px 8px 36px; font-family:Arial, Helvetica, sans-serif; color:#1f2937;">
                                        <h1 style="margin:0 0 16px 0; font-size:22px; line-height:30px; font-weight:bold; color:#111827;">
                                            Հաստատեք Ձեր էլ. փոստը
                                        </h1>
                                        <p style="margin:0 0 12px 0; font-size:15px; line-height:24px; color:#374151;">
                                            Հարգելի հաճախորդ,
                                        </p>
                                        <p style="margin:0 0 24px 0; font-size:15px; line-height:24px; color:#374151;">
                                            Ձեր էլ. փոստի հասցեն {{ $brand }}-ում հաստատելու համար տրամադրեք ստորև նշված կոդը մեր աշխատակցին։
                                        </p>
                                    </td>
                                </tr>

                                {{-- Code --}}
                                <tr>
                                    <td align="center" style="padding:0 36px;">
                                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#eef3ff; border:1px solid #d5e0fb; border-radius:10px;">
                                            <tr>
                                                <td align="center" style="padding:22px 12px 6px 12px; font-family:Arial, Helvetica, sans-serif; font-size:13px; line-height:18px; color:#4b5563; text-transform:uppercase; letter-spacing:1px;">
                                                    Հաստատման կոդ
                                                </td>
                                            </tr>
                                            <tr>
                                                <td align="center" style="padding:0 12px 22px 12px; font-family:'Courier New', Courier, monospace; font-size:36px; line-height:44px; font-weight:bold; letter-spacing:10px; color:#14306b;">
                                                    {{ $code }}
                                                </td>
                                            </tr>
                                        </table>
                                    </td>
                                </tr>

                                <tr>
                                    <td style="padding:20px 36px 8px 36px; font-family:Arial, Helvetica, sans-serif;">
                                        <p style="margin:0 0 24px 0; font-size:14px; line-height:22px; color:#374151; text-align:center;">
                                            Կոդը գործում է <strong>{{ $minutes }} րոպե</strong>։
                                        </p>
                                    </td>
                                </tr>

                                {{-- Security note --}}
                                <tr>
                                    <td style="padding:0 36px 36px 36px;">
                                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#fff8eb; border-left:4px solid #f59e0b; border-radius:6px;">
                                            <tr>
                                                <td style="padding:14px 16px; font-family:Arial, Helvetica, sans-serif; font-size:13px; line-height:20px; color:#5b4511;">
                                                    <strong>Անվտանգության համար.</strong> կոդը տրամադրեք միայն {{ $brand }}-ի աշխատակցին՝ մասնաճյուղում Ձեր այցի ընթացքում։ Մի՛ փոխանցեք այն հեռախոսով, հաղորդագրությամբ կամ այլ անձանց։
                                                    Եթե Դուք այս հարցումը չեք կատարել, պարզապես անտեսեք այս նամակը։
                                                </td>
                                            </tr>
                                        </table>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    {{-- Footer --}}
                    <tr>
                        <td align="center" style="padding:24px 16px 0 16px; font-family:Arial, Helvetica, sans-serif; font-size:12px; line-height:18px; color:#8a94a6;">
                            Սա ավտոմատ հաղորդագրություն է, խնդրում ենք չպատասխանել դրան։<br>
                            &copy; {{ date('Y') }} {{ $brand }}։ Բոլոր իրավունքները պաշտպանված են։
                        </td>
                    </tr>

                </table>

            </td>
        </tr>
    </table>
</body>
</html>
