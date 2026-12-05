# Front-end prompt: agreement (Համաձայնագիր) downloads

Paste the block below into a session opened in `DC_New_frontend`.

---

Add agreement (Համաձայնագիր) downloads to the contract page.

## Background
The backend now creates an **agreement** every time a contract amount is re-provided
(`POST contracts/reprovide-amount`, the existing `reprovideAmount` thunk). Agreements are numbered
`{contract num}/1`, `/2`, `/3` … (e.g. `A-26-00119/1`) and are downloaded as a `.docx`.
The "Տպել բոլոր փաստաթղթերը" zip already includes them; this task adds single-agreement downloads.

## Backend API (already implemented)
- `GET /contracts/agreements/{agreementId}/download` → `.docx` blob. Permission: `download_contract_file`.
- `GET /contracts/{id}/agreements` → `{ data: [{ id, num, date, amount, lump_amount, principal_after, deadline }] }`.
  Permission: `view_contracts`. (Usually not needed — the contract detail already has the list.)
- Contract detail (`getContractById`, the object used as `selectedContract` / `contractorData`) now has:
  - `agreements`: `[{ id, num, date: "dd-mm-yyyy", amount, lump_amount, principal_after, deadline: "dd-mm-yyyy" }]`, ordered /1, /2, /3.
  - `history[i].agreement`: `{ id, num }` on the **"ՄԳ տրամադրում"** row created by a re-provide; `null` on every other row
    (including the initial disbursement).
- `reprovideAmount` response now also contains `agreement_id`.

## Tasks
1. **Thunk** — in `src/store/slices/contracts/slice.js` add `downloadAgreement({ id, num })`, following
   `downloadIndividualContractSheet`: `$api.get(\`/contracts/agreements/${id}/download\`, { responseType: "blob" })`,
   save as `` `${num.replaceAll("/", "-")}_համաձայնագիր.docx` ``, same error handling.
2. **History card** — in `src/components/HistoryCard/HistoryCard.jsx`:
   - accept the new `agreement` prop (it arrives via `{...item}` from `HistoryList`);
   - in the `"ՄԳ տրամադրում"` details block, when `agreement` is set, add a row like the ones in the
     `"Պայմանագրի Բացում"` block: label `Համաձայնագիր {agreement.num}` + `fileIcon` that dispatches `downloadAgreement(agreement)`.
   - Leave the header file icon behaviour as it is (it downloads the order).
3. **Contract menu** — in `src/components/PaymentsList/PaymentsList.jsx`, in the ⋯ menu after "Վարկային քաղվածք",
   add one `menuItem` per `selectedContract.agreements` entry: `Համաձայնագիր {num}` → `downloadAgreement`.
   Render nothing extra when the list is empty or missing.
4. **After re-provide** — in `confirmReprovide`, after the successful `reprovideAmount(...).unwrap()`, if the result has
   `agreement_id`, download it right away: take `num` from the refreshed `selectedContract.agreements`
   (the thunk already re-fetches the contract) and fall back to `agreement_${agreement_id}` for the filename.
   A failed download must not show the re-provide as failed.

## Constraints
- Use the existing styles/classes (`signingDetailsRow`, `fileIcon`, `menuItem`); no new libraries.
- Hide the download controls if the user lacks `download_contract_file`, using
  `hasPermission(user, "download_contract_file")` from `@/utils/permissions` as `PaymentsList.jsx` does.
  `HistoryCard.jsx` has no `user` yet — read it from the store the same way `PaymentsList.jsx` gets it.
- Don't change anything else in these components.

## Done when
- A contract with no re-provides looks exactly as before.
- After one re-provide: the new "ՄԳ տրամադրում" history row shows "Համաձայնագիր …/1" with a working download, the ⋯ menu lists it,
  and the agreement downloads automatically after the re-provide.
- After three re-provides: /1, /2, /3 each appear on their own history row and in the menu, in order.
- `npm run build` passes.
