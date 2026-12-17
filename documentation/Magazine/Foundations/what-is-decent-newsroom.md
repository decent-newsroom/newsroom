# What is Decent Newsroom?

An essay on soil temperature can appear in three places at once. Its author lists it among her field reports. A gardener saves it alongside instructions for sowing beans. An editor places it in the spring issue of a magazine. Each person has made a different choice about the same piece of writing.

Decent Newsroom is a free and open-source application for reading, writing and organising publications on Nostr. Nostr is a protocol, a set of rules that allows independently developed applications to exchange signed messages. In Newsroom, those messages can carry the text of an essay or describe how several essays belong together.

## A reader's collection

Suppose Mira finds the soil temperature essay while browsing a magazine in the Newsstand. She can read the public article without signing in. The author describes how she measured the temperature at different depths and includes a diagram of the garden beds.

Mira wants to find the article again in April. She signs in with her Nostr identity and saves it to a reading list called *Spring planting*. In the Reading Nook she can return to the list and open the essay alongside the other material she collected. Another reader might group the same essay with articles on the design of field experiments.

## An author's work

The author composed the essay in the article editor, added a title and summary, and previewed the result. When she published it, her signing software produced a digital signature covering the text and its associated information. A reading application can use the signature to check whether the article still matches what she signed.

The signed message is called an *event*. A server that receives events and supplies them to reading applications is called a *relay*. Other applications that support long-form articles can display the essay if they can retrieve its event.

## An editor's selection

The magazine editor creates a section called *Field methods*. She places the essay between a guide to choosing a thermometer and a report on how shade affects a garden bed. In the magazine wizard she can review the sequence before signing the publication index, an ordered list of references.

The distinction between the index and the article matters when the editor wants to make a change. She can move the essay to the beginning of the section by revising the index. Correcting a measurement in the essay requires a new revision signed under the author's original key. A reader can check the signature on the essay and the signature on the editor's selection independently.
