-- PlateShare Database Security
-- Create a restricted application account

CREATE USER 'plateshare_app'@'localhost'
IDENTIFIED BY 'REPLACE_WITH_PASSWORD';

-- User registration and login
GRANT SELECT, INSERT
ON `myf8sg_b`.`User`
TO 'plateshare_app'@'localhost';

-- Recipe management
GRANT SELECT, INSERT, UPDATE, DELETE
ON `myf8sg_b`.`Recipe`
TO 'plateshare_app'@'localhost';

-- Ingredient management
GRANT SELECT, INSERT, UPDATE
ON `myf8sg_b`.`Ingredient`
TO 'plateshare_app'@'localhost';

GRANT SELECT, INSERT, DELETE
ON `myf8sg_b`.`Contains`
TO 'plateshare_app'@'localhost';

-- Friend management
GRANT SELECT, INSERT, DELETE
ON `myf8sg_b`.`FriendsWith`
TO 'plateshare_app'@'localhost';

-- Recipe keywords
GRANT SELECT, INSERT, DELETE
ON `myf8sg_b`.`RecipeKeyword`
TO 'plateshare_app'@'localhost';

-- Meal categories
GRANT SELECT, INSERT, DELETE
ON `myf8sg_b`.`RecipeMealCategory`
TO 'plateshare_app'@'localhost';

-- Recipe cuisines
GRANT SELECT, INSERT, DELETE
ON `myf8sg_b`.`RecipeCuisine`
TO 'plateshare_app'@'localhost';

-- Review management
GRANT SELECT, INSERT, UPDATE, DELETE
ON `myf8sg_b`.`Review`
TO 'plateshare_app'@'localhost';

-- Saved recipes
GRANT SELECT, INSERT, DELETE
ON `myf8sg_b`.`Saves`
TO 'plateshare_app'@'localhost';

-- Verify permissions
SHOW GRANTS FOR 'plateshare_app'@'localhost';
