# Publishing the work of multiple authors

Two articles arrive with the title *A census of street trees*. One describes a survey of the whole city. The other covers a single district. The editor of an urban forestry magazine wants to publish both alongside a photographer's account of how the survey was conducted.

A title is a poor way to distinguish the two surveys. A more useful starting point is to ask each contributor for the address of the published article, the credit they would like readers to see and the version they have agreed to include.

## Identify each contribution

A long-form article on Nostr has a *coordinate*. It combines the article kind `30023`, the author's public key and an identifier chosen for the work. Contributors may send the coordinate as a shareable address beginning with `naddr`, the form described in the NIP-19 specification for sharing identifiers. Open each address and compare the text and the publishing account with the contributor's description.

In this example, the district survey appears under a neighbourhood association's account. Two volunteers wrote the field notes. The account's signature identifies the key used to publish the article. The byline credits the volunteers. Ask the association to check the byline and the photographer to confirm how the images should be credited. Record those decisions alongside the article addresses.

Keep the event ID of each revision you reviewed. This gives the editorial team a precise answer if a contributor later asks which version the editor saw. Retain the signed event as well if the issue needs an archival record.

## Sign the selection

In the Decent Newsroom magazine wizard, put both surveys in a category called *Results* and the photographic account under *Fieldwork*. On **Review & Sign**, check that each survey opens with the intended geographic scope. If a preview is unavailable, verify the address with the contributor before including it.

The editor signs indexes that refer to the articles. Each article retains its original signature. Copying a contributor's text into the editor's own article and signing it would create another work under a different key. Linking to the original also lets the writer issue a correction at the address readers already use.

## Decide who makes a correction

Suppose the city survey counted two adjoining streets twice. The survey team can correct the total and publish a new revision under the original coordinate. A reader who retrieves that revision through the magazine will see the corrected figure. Check any figure quoted in the magazine's own summary separately. A sentence copied into a summary stays as written until the editor changes it.

If the two survey addresses were transposed in the contents, the editor can correct their order in the category index. The contributors can leave their articles untouched. In either case, tell readers where the correction was made and whether it changes the comparison between the city and the district.
