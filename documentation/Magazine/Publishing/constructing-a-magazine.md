# Constructing a magazine

A soil test means little to a gardener who has yet to decide where to plant. For a small magazine called *Beds in Spring*, an editor chooses three articles and a reading order. A guide to mapping shade comes first, followed by instructions for taking a soil sample. A third article uses those observations to choose plants for the site.

To follow this example in Decent Newsroom, choose three published articles you can open and have your Nostr signer available. Work out how the articles belong together before entering their addresses. A sentence describing what the reader will know by the end makes a useful test of the selection.

## Set up the publication

Sign in, open the **Newsstand** and choose **Create magazine**. On the **Magazine Setup** page, enter the title and a short summary. For *Beds in Spring* the summary might read “Map the light and examine the soil in one garden bed before choosing what to grow.” Check how the title and summary fit together in the preview. Add a cover image if you have one.

Under **Magazine Categories**, create two sections called *Observing the site* and *Choosing plants*. Use **Add category** for the second section and the drag handles to arrange them.

The wizard also lets you choose an existing reading list as a category. That choice links the magazine to the list and its contents. Later changes to the list can therefore affect the magazine. In this example, create both categories from scratch so you can select the contents of each in the next step.

## Attach the three articles

On **Attach Articles**, search for the guide to mapping shade. Choose **Copy** beside the result. This copies its *coordinate*, an address made up of the article kind, the author's public key and an identifier for the work.

Under *Observing the site*, paste the coordinate into an article field. Use **Add coordinate** when you need another field. Put the soil sampling guide second and the plant selection article under *Choosing plants*. An article address beginning with `naddr1` also works in these fields. Existing reading lists skip this step.

## Check the result

On **Review & Sign**, compare the preview with your plan. Look for two sections, three articles and the intended sequence. If an article is missing, go back and check the address before signing.

Choose **Sign & Publish**. For this example, expect three separate signing requests. The first two are for the category indexes, each an ordered list of article references. The last is for the magazine index, which points to the categories. All three are publication indexes of kind `30040`, as described in the curated publications specification NKBIP-01.

Read the status for any skipped items. The wizard can advance after a partial result. Open the magazine from **My Magazines** and follow both categories through to the articles. A reader should be able to start with the shade map and finish with the planting choices.
