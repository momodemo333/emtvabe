# Official Intervat schemas

Unchanged copies of the XML schemas published by the Belgian FPS Finance for
Intervat, used to validate every file emtvabe produces before it is offered
for download.

Source page: <https://finances.belgium.be/fr/E-services/Intervat/documentation-technique>
(Intervat 14.x), downloaded on 27 November 2026.

| File | Archive | Namespace |
|---|---|---|
| `NewTVA-in_v0_9.xsd` (periodic VAT return, root `VATConsignment`) | `NewTVA-in_v0_9-20231231.zip` | `http://www.minfin.fgov.be/VATConsignment` |
| `NewICO-in_v0_9.xsd` (intra-community listing, root `IntraConsignment`) | `NewICO-in_v0_9.zip` | `http://www.minfin.fgov.be/IntraConsignment` |
| `NewLK-in_v0_9.xsd` (annual client listing, root `ClientListingConsignment`) | `NewLK-in_v0_9.zip` | `http://www.minfin.fgov.be/ClientListingConsignment` |
| `IntervatInputCommon_v0_9.xsd` | `IntervatInputCommon_v0_9-20240703.zip` | `http://www.minfin.fgov.be/InputCommon` |
| `IntervatIsoTypes_v0_9.xsd` | `IntervatIsoTypes_v0_9-20240806.zip` | `http://www.minfin.fgov.be/IsoTypes` |
| `commontypes_v1.xsd`, `isotypes_v1.xsd` | `commontypes_v1.zip`, `isotypes_v1.zip` | `urn:ec.europa.eu:taxud:fiscalis:common:v1` |

Archives: `https://finances.belgium.be/sites/default/files/downloads/<archive>`
(`isotypes_v1.zip` on `financien.belgium.be`).

The official archives ship `commontypes_v1 (1).xsd` and `isotypes_v1 (1).xsd`;
they are renamed here to the names the `schemaLocation` attributes expect.
Content is unchanged. `SHA256SUMS` lists the checksums (checked by the unit
tests). When the FPS Finance publishes a new version, replace the files,
update this table and `SHA256SUMS`, and run the tests.
