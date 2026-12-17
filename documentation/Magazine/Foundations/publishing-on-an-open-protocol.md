# Publishing on an open protocol

Suppose a neighbourhood association publishes a report on the restoration of a stream. The author writes it in Decent Newsroom. A reader opens it in a different application and sees the same observations and photographs, arranged in a different typeface and page layout. How much of the original publication did the two applications need to share?

Both applications need to understand the rules for representing and exchanging the article. Nostr makes those rules public. Developers can implement them independently, a property known as *interoperability*. Following the report through publication shows where that interoperability begins and where it ends.

## From manuscript to signed event

The author enters the report, adds a title and summary, and checks the preview. Newsroom prepares an *event*, a structured message containing the article and information about it. The long-form convention, Nostr Implementation Possibility 23 (NIP-23), specifies Markdown for the body. A heading therefore travels with the report as a short piece of text that a reading application can recognise and format.

The author approves a request from the editor to sign the event. The signing software returns a digital signature that another application can verify using the author's public key. A reader can enlarge the type or change the page layout without affecting this check. Changing a measurement in the signed text would invalidate the original signature.

## A local save and a network result

Decent Newsroom verifies the event and saves a local record. It then attempts to send the signed event to selected relays, independent servers that receive and supply Nostr events. These steps can have different outcomes. A report can open on the author's Newsroom instance even if a network connection failed during distribution.

A useful check is to retrieve the report from a relay through a second client, an application that communicates with relays. Each event has an identifier derived from its signed data. If the second client verifies the event and its identifier matches the author's copy, the reader has evidence that the relay supplied this particular revision. A matching title alone leaves open the possibility that the reader found an earlier revision.

## What travels with the text

Consider the photographs. If the author inserted a link to a photograph, the signed text contains its web address. The image file may reside on an entirely separate server. If that server closes, a reader can still retrieve and verify the report while seeing a gap where the photograph once appeared.

For a report intended to document change over many years, this distinction affects what the association should keep. A copy of the signed event preserves the wording and the links. Preserving the photographic record also requires keeping the image files and enough information to match each one to the report.
