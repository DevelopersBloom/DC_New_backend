# Contract Agreements (Համաձայնագիր) — Implementation Plan

## What an agreement is

An agreement documents an **additional tranche paid out under an existing contract**.
In the backend this is the existing re-provide flow:
`ContractControllerNew::reprovideContractAmount` (`POST /contracts/reprovide-amount`).

Every successful re-provide creates one agreement.

Templates:
- `public/files/agreement_car_template.docx` (source: `Agreement_contract_car_template.docx`)
- `public/files/agreement_gold_template.docx` (source: `Agreement_contract_gold_template.docx`)

Not to be confused with the existing `public/files/agreement.docx` (the marital-status consent form).

## Data model — `contract_agreements`

| column | meaning |
|---|---|
| `contract_id` | parent contract |
| `deal_id` | the re-provide deal |
| `num` | `{contract num}/1`, `/2`, … |
| `date` | re-provide date |
| `amount` | the tranche (delta) |
| `lump_rate`, `lump_amount` | fee on the delta (same calculation as `createReprovideOrderAndHistory`) |
| `principal_after` | outstanding principal after the payout |
| `interest_annual_rate` | `interest_rate * 365` at that moment |
| `effective_annual_rate` | **copied from the contract as-is**, see below |
| `deadline` | contract deadline after the re-provide |
| `schedule` | JSON snapshot of the `initial` payments right after `rebuildScheduleFromDate` |
| `created_by`, timestamps, soft deletes | |

The schedule is a snapshot because `rebuildScheduleFromDate` soft-deletes and recreates
`initial` payments; reading it live would change Appendix 1 after later payments.

## Flow

1. Inside the re-provide DB transaction, after `rebuildScheduleFromDate` and before commit,
   create the `ContractAgreement` row.
2. `FileController::generateAgreementDocx(ContractAgreement)` fills the template.
   Client fields come from a helper shared with `generateMainContractDocx`.
3. Placeholders:
   - `num`, `date` → agreement
   - `main_contract_num`, `main_contract_date` → contract
   - `agreement_amount` → delta
   - `contract_amount` → principal after the payout
   - `interest_annual_rate`, `effective_annual_rate`, `lump_rate`, `deadline` → agreement row
   - `mother_amount` → `contracts.estimated_amount`
   - `vehicle_vin` → first item's `identification` (car only)
   - `p_d`, `p_m`, `p_i`, `p_a`, `p_r` → schedule snapshot
4. Routes (behind `can:download_contract_file`):
   - `GET /contracts/{id}/agreements`
   - `GET /contracts/agreements/{agreementId}/download`
   - add agreements to `ContractDetailResource` and the download-all zip
5. When a contract is cancelled or a re-provide is reversed, soft-delete the matching agreement.

## ⚠️ Known limitation: effective annual rate is NOT recalculated

Re-provide does not recalculate `contracts.effective_annual_rate` today, and this
implementation deliberately leaves that logic unchanged.

So the agreement shows the **contract's original effective annual rate**, even though the
new tranche, its lump fee and the rebuilt schedule change the real effective rate.
This value is also used in the borrower's handwritten confirmation line
("Ես՝ …, գիտակցում եմ, որ տարեկան փաստացի տոկոսադրույքը կազմում է …").

Follow-up (not in scope now): compute the post-re-provide rate with `EffectiveRateService`
(outflow = principal after payout − lump fee on delta; inflows = new schedule), store it on
the agreement and decide whether to update the contract too.

## Template status

- Main contract templates (bilateral car, gold, trilateral pledger) in `public/files` are the
  lawyer's revised versions (commits 5def6cd9, 61b292ef, df85b032) with all placeholders. The
  `*revised.docx` files in the project root are older drafts — ignore them.
- Agreement templates: "Հավելված N-ով" → "Հավելված 1-ով" and yellow highlights removed (done).
- Still open in the agreement templates:
  - Car: borrower's bank hard-coded as "Ամերիաբանկ" in the payout row (gold uses `${bank_name}`).
  - Both: "Վարկային կոդ՝" in Appendix 1 is empty — value to decide.
  - No trilateral agreement: for contracts with a pledger (Գրավատու) the car agreement has only
    the borrower and lender, so the pledger does not sign the extended security.

## Implementation notes

- Contract cancellation never applies to contracts with agreements (re-provide requires a
  disbursed contract, which `ContractCancellationService::blockingReason` blocks). Reversal of
  a re-provide goes through deal deletion; `Deal::deleting` soft-deletes the agreement.
- Agreements are also added to the `GET /contracts/download/{id}` zip.
- `updateContractNumber` renumbers the contract's agreements (`{new num}/{sequence}`).
- **Pre-existing bug found:** re-provide on `classic` contracts fails with
  `Undefined array key "principal_payment"` — `ContractService::rebuildScheduleFromDate`
  reads `principal_payment` from `buildClassicSchedule()` rows, which don't have it.
  Not caused by agreements; tests use amortized contracts.

## Open decisions (current defaults)

- Car-purchase contracts: no agreement template — reuse car template.
- Backfill past re-provides: no, new ones only.
